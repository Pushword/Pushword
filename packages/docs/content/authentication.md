---
title: 'Authentication - OAuth, Magic Link and Password'
h1: Authentication
publishedAt: '2025-01-22 12:00'
toc: true
---

Three login methods: password, magic link (passwordless) and OAuth (60+ providers via [KnpUOAuth2ClientBundle](https://github.com/knpuniversity/oauth2-client-bundle)).

## Login Flow

1. The user enters their email.
2. The password form is shown. If the account exists, a [magic link](#magic-link) is emailed at the same time, whether or not it has a password.

The response is identical for unknown addresses, so the form does not reveal which accounts exist. If OAuth is configured, provider buttons also appear on the login page.

Rate limits, per 15 minutes; a client is an IPv4 address or an IPv6 /64:

| Step | Limit | `framework.rate_limiter` |
| --- | --- | --- |
| Email step, magic links and codes | 20 per client, 5 per email address | `login_email`, `login_address` |
| Password attempts | 5 per account and client, 25 per client | `login_throttling_account`, `login_throttling_network` |

## User Management with Flat Files {id=users-yaml}

Users can be defined in `config/users.yaml` and synced to the database by the [flat extension](/extension/flat#user-sync), to version-control who has access.

```yaml
users:
  - email: admin@example.com
    roles: [ROLE_SUPER_ADMIN]
    locale: en
    username: Admin

  - email: editor@example.com
    roles: [ROLE_EDITOR]
    locale: fr
    username: Editor
```

```bash
php bin/console pw:flat:user-sync   # users only
php bin/console pw:flat:sync        # pages, media and users
```

- **The file is the source of truth**: database users missing from it are deleted.
- New users are created **without password** (they log in by magic link or OAuth).
- Existing users get their roles and username updated, and their locale when the file gives one; **passwords are never synced**.
- Without `config/users.yaml`, user sync is skipped and no user is touched.

## Admin language {id=admin-language}

The admin speaks the language set on the account, **Interface language** in the user form or `locale` in
`config/users.yaml`. Left empty, it follows the `default_locale` of the app. The language of
the pages themselves never depends on it.

## Magic Link (Passwordless) {id=magic-link}

Step 1 of the login form emails every existing account two links:

- **Login link**: one-click login
- **Set password link**: sets a password for future logins

Their tokens are:

- **Hashed** (SHA-256) in database
- **Single-use** (marked as used after consumption)
- **Time-limited** (1 hour TTL)
- **Superseded** when a new magic link is requested

A used, expired or superseded link never works again, except that a login link still
offers code recovery (below) for 24 hours after it was sent.

Opening a login link on any device loads a page without consuming it. Its script
submits a CSRF-protected POST once the page is active and visible; HEAD and GET
never authenticate. Without JavaScript, the page offers a sign-in button.

After signing in with a link or its recovery code, the browser stays signed in for
up to 100 days from that sign-in, even after closing the browser. Pushword sets
`framework.session.gc_maxlifetime` to 100 days by default. If your application uses
its own session storage or cleanup, keep its retention at least this long.

If the link is used, expired or superseded, **Receive a sign-in code** starts a new
email authentication attempt. No code is sent by merely opening the page. The
second email contains an eight-digit code, valid for ten minutes with five attempts
across browsers. Requests share the login form's IP/address limits, with at least
one minute between codes for a link. Recovery ends 24 hours after the link was sent:
the page then returns to the login form with the expired-link message, even for a
code already sent, so the visitor requests a new link. Only a hash is stored; the
code never appears in a URL. Successful recovery revokes sessions issued by that link, while preserving
password/OAuth sessions and sessions issued by other links. A full browser scanner
can still complete the automatic login before recovery; the code cannot undo access
that has already occurred. Opening a link while already signed in as its account goes
straight to the admin.

## Password Reset {id=password-reset}

Disabled by default. When enabled, the password step links to `/login/forgot-password`,
which emails a set-password link (single-use, valid one hour). The page answers the same
way for unknown addresses and shares the login form's rate limits.

```yaml
pushword:
  enable_password_reset: true
```

An account created with `pw:user:create --require-password-change` can only set a new
password at `/login/change-password` until it does.

## OAuth (Any Provider) {id=oauth}

### Installation

1. Install the bundle and the providers you need:

```bash
composer require knpuniversity/oauth2-client-bundle

composer require league/oauth2-google        # Google
composer require thenetworg/oauth2-azure     # Microsoft/Azure
composer require league/oauth2-github        # GitHub
# Full list: https://github.com/thephpleague/oauth2-client/blob/master/docs/providers/thirdparty.md
```

2. Declare each provider in `config/packages/knpu_oauth2_client.yaml` with `redirect_route: pushword_oauth_check` and `redirect_params: { provider: <name> }` — see the [provider examples](#provider-examples) below. A login button appears for each configured provider.

OAuth never creates users: only accounts that already exist (from `users.yaml` or the admin) can log in, and an unknown email is refused.

### Verified Emails {id=oauth-verified-email}

The email is what links a provider's identity to a Pushword account, so a login is refused
unless the provider vouches for it:

| Provider | Accepted when |
| --- | --- |
| GitHub | the address is the primary one and is verified |
| Microsoft | `tenant` names your own directory, or the ID token carries a true `xms_edov` claim |
| Google and any other | the user info carries a true `email_verified` (or `verified_email`) |

A provider that sends no such flag, Facebook for instance, needs its own authenticator.

### Provider Examples

#### Google {id=google-oauth}

1. Go to [Google Cloud Console](https://console.cloud.google.com/apis/credentials)
2. Create a new project (or select existing)
3. Go to **APIs & Services** → **Credentials**
4. Click **Create Credentials** → **OAuth client ID**
5. Select **Web application**
6. Add authorized redirect URI: `https://your-domain.com/login/oauth/google/check`
7. Copy the **Client ID** and **Client Secret**

Configuration:

```yaml
# config/packages/knpu_oauth2_client.yaml
knpu_oauth2_client:
    clients:
        google:
            type: google
            client_id: '%env(OAUTH_GOOGLE_CLIENT_ID)%'
            client_secret: '%env(OAUTH_GOOGLE_CLIENT_SECRET)%'
            redirect_route: pushword_oauth_check
            redirect_params: { provider: google }
            access_type: online
            # Optional: restrict to Google Workspace domain
            hosted_domain: '%env(default::OAUTH_GOOGLE_HOSTED_DOMAIN)%'
```

#### Microsoft/Azure {id=microsoft-oauth}

1. Go to [Azure Portal - App registrations](https://portal.azure.com/#blade/Microsoft_AAD_RegisteredApps/ApplicationsListBlade)
2. Click **New registration**
3. Enter a name and select account types:
   - **Single tenant**: Only your organization (recommended)
   - **Multitenant**: Any Azure AD directory
   - **Personal accounts**: Include personal Microsoft accounts
4. Add redirect URI: `https://your-domain.com/login/oauth/microsoft/check`
5. Go to **Certificates & secrets** → **New client secret**
6. Copy the **Application (client) ID**, the **Directory (tenant) ID** and the **Secret value**

Configuration:

```yaml
# config/packages/knpu_oauth2_client.yaml
knpu_oauth2_client:
    clients:
        microsoft:
            type: azure
            client_id: '%env(OAUTH_MICROSOFT_CLIENT_ID)%'
            client_secret: '%env(OAUTH_MICROSOFT_CLIENT_SECRET)%'
            redirect_route: pushword_oauth_check
            redirect_params: { provider: microsoft }
            tenant: '%env(OAUTH_MICROSOFT_TENANT)%'
            # The 1.0 endpoint, the bundle's default, leaves out the email of your own users
            default_end_point_version: '2.0'
```

The administrator of any directory chooses the email of its users. With a shared tenant
(`common`, `organizations` or `consumers`), Pushword therefore refuses every login until you add
the [`xms_edov` optional claim](https://learn.microsoft.com/entra/identity-platform/optional-claims-reference)
to the app's ID token: it tells whether the owner of the email's domain has been verified.

#### GitHub {id=github-oauth}

1. Go to [GitHub Developer Settings](https://github.com/settings/developers)
2. Click **New OAuth App**
3. Set Authorization callback URL: `https://your-domain.com/login/oauth/github/check`
4. Copy the **Client ID** and generate a **Client Secret**

Configuration:

```yaml
# config/packages/knpu_oauth2_client.yaml
knpu_oauth2_client:
    clients:
        github:
            type: github
            client_id: '%env(OAUTH_GITHUB_CLIENT_ID)%'
            client_secret: '%env(OAUTH_GITHUB_CLIENT_SECRET)%'
            redirect_route: pushword_oauth_check
            redirect_params: { provider: github }
```

### Environment Variables

Add your OAuth credentials to `.env.local`:

```bash
# Google
OAUTH_GOOGLE_CLIENT_ID=your-client-id.apps.googleusercontent.com
OAUTH_GOOGLE_CLIENT_SECRET=your-client-secret

# Microsoft
OAUTH_MICROSOFT_CLIENT_ID=your-azure-client-id
OAUTH_MICROSOFT_CLIENT_SECRET=your-azure-client-secret
OAUTH_MICROSOFT_TENANT=your-directory-tenant-id

# GitHub
OAUTH_GITHUB_CLIENT_ID=your-github-client-id
OAUTH_GITHUB_CLIENT_SECRET=your-github-client-secret
```

### Testing Locally

For local development, use `https://localhost` or `https://127.0.0.1` as your redirect URI in the OAuth provider console. You may need to run your Symfony server with HTTPS:

```bash
symfony server:ca:install
symfony server:start
```

## Log In as Another User {id=impersonation}

A super administrator can browse the admin as any account that reaches `ROLE_EDITOR`, from **Log in as** in the row menu of the user list. An amber banner then stays at the top of every admin page until its **Back to my account** button returns you to the user list under your own session.

Every change made meanwhile is saved under the borrowed account: a page's `editedBy` names that editor, not you.

Symfony's [`switch_user`](https://symfony.com/doc/current/security/impersonating_user.html) handles both forms on a dedicated POST route with CSRF protection. Custom admin templates can use `impersonation_form()` and `impersonation_exit_form()` for the form action and hidden fields. Only `ROLE_ALLOWED_TO_SWITCH` may switch, and `ROLE_SUPER_ADMIN` is the only role that inherits it.

For custom sensitive actions, Symfony's
[recent authentication checks](https://symfony.com/blog/new-in-symfony-8-2-sudo-mode)
can require a fresh sign-in. Pair them with a re-authentication entry point that
works for the site's enabled login methods. Test that users with passwordless
accounts can complete the challenge.

For a site that uses a single identity provider, Symfony's
[native OpenID Connect authenticator](https://symfony.com/blog/new-in-symfony-8-2-openid-connect-login)
is an alternative integration. Bind verified identities to the site's existing
accounts and check that unknown identities are refused before switching providers.

## Security Best Practices

1. **Never commit OAuth secrets** to version control. Use `.env.local` or environment variables.

2. **Restrict OAuth domains** when possible:
   - Google: Use `OAUTH_GOOGLE_HOSTED_DOMAIN` to limit to your organization
   - Microsoft: Set `OAUTH_MICROSOFT_TENANT` to your directory ID, never to "common"

3. **Use HTTPS** in production. OAuth providers require HTTPS for redirect URIs (except localhost for testing).

## Troubleshooting

### "No account found with this email"

The OAuth email doesn't match any user in the database. Add the user to `config/users.yaml` and run:

```bash
php bin/console pw:flat:user-sync
```

### "Could not retrieve email from OAuth provider"

The OAuth provider didn't return an email. Ensure your OAuth app has the `email` scope permission configured in the provider's console. A GitHub App needs the **Email addresses** account permission.

### "The OAuth provider did not confirm that this email address is yours"

See [which emails are accepted](#oauth-verified-email). On Microsoft, set `tenant` to your directory ID.

### OAuth buttons don't appear

1. Verify `knpuniversity/oauth2-client-bundle` is installed
2. Check your `config/packages/knpu_oauth2_client.yaml` configuration exists and is valid
3. Clear cache: `php bin/console cache:clear`

### Magic link email not received

1. Check spam folder
2. Verify mailer is configured in `.env`:
   ```bash
   MAILER_DSN=smtp://user:pass@smtp.example.com:587
   ```
3. Check Symfony logs for mailer errors
