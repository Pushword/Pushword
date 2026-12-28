# Pushword JS Helper

Front-end **JavaScript helpers** for Pushword themes — live forms, lightbox, client-side search, scroll enhancers and more. Installed from GitHub as `@pushword/js-helper`.

[![Latest Version](https://img.shields.io/github/tag/pushword/pushword.svg?style=flat&label=release)](https://github.com/Pushword/Pushword/tags)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat)](LICENSE)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/Pushword/Pushword/run-tests.yml?branch=main)](https://github.com/Pushword/Pushword/actions)

[![Code Coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FPushword%2FPushword%2Fbadges%2Fcoverage.json)](https://github.com/Pushword/Pushword/actions/workflows/run-tests.yml)

## Features

- **Live blocks and forms** (`liveBlock`) for [Conversation](https://github.com/Pushword/conversation).
- **Client-side search** (`PushwordSimpleSearch`) and **lightbox** (GLightbox).
- **Scroll enhancers**, show-more, unpublished-link helpers. Clickable blocks are
  pure CSS: `.clickable` in `src/clickable.css` (imported by `app.css`, importable
  on its own) stretches the inner link over the box — the one marked
  `.clickable-link` when the box holds several.

## Installation

```shell
yarn add @pushword/js-helper@github:Pushword/js-helper
```

The package is no longer published on npm, where the last version is outdated. The lockfile pins a
commit: run `yarn upgrade @pushword/js-helper` to get a newer one.

## Documentation

Visit [pushword.piedweb.com/themes](https://pushword.piedweb.com/themes).

## The Pushword ecosystem

Pushword is a modular CMS — one [Symfony](https://symfony.com) bundle for the core and one bundle per feature. See the full list and guides at [pushword.piedweb.com/extensions](https://pushword.piedweb.com/extensions).

## Contributing

If you're interested in contributing to Pushword, please read our [contributing docs](https://pushword.piedweb.com/contribute) before submitting a pull request.

## Credits

- [PiedWeb](https://piedweb.com)
- [All Contributors](https://github.com/Pushword/Pushword/graphs/contributors)

## License

The MIT License (MIT). Please see [License File](https://pushword.piedweb.com/license) for more information.

<p align="center"><a href="https://dev.piedweb.com">
<img src="https://raw.githubusercontent.com/Pushword/Pushword/f5021f4c5d5d3ab3f2858ec2e4bdd70818806c6a/packages/admin/src/Resources/assets/logo.svg" width="200" height="200" alt="PHP Packages Open Source" />
</a></p>
