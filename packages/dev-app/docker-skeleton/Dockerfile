# syntax=docker/dockerfile:1
#
# Pushword on FrankenPHP. Copied into your project by `php bin/console pw:docker:init`.
# The layout follows dunglas/symfony-docker; what differs is documented inline, and in
# https://pushword.piedweb.com/docker

# Both indexes pin the PHP 8.6 release built with Go 1.27.5. Rebuild the
# binary until the upstream image also includes the patched x/net module.
FROM dunglas/frankenphp:1.14.1-builder-php8.6@sha256:8d7698d565d625eba0a8203f02018cad72b9b16ae15f83290cd6dbefc6829f4f AS frankenphp_builder

WORKDIR /go/src/app/caddy
RUN go get golang.org/x/net@v0.64.0

WORKDIR /go/src/app/caddy/frankenphp
RUN GOBIN=/patched ../../go.sh install -buildvcs=false \
	-ldflags "-w -s -X 'github.com/caddyserver/caddy/v2.CustomVersion=FrankenPHP v1.14.1 PHP $PHP_VERSION Caddy' -X 'github.com/caddyserver/caddy/v2.CustomBinaryName=frankenphp' -X 'github.com/caddyserver/caddy/v2/modules/caddyhttp.ServerHeader=FrankenPHP Caddy'"

FROM dunglas/frankenphp:1.14.1-php8.6@sha256:daa6a68f8d59f5d09a1d0ea981e8193c6a9edb8ea81b3071d2b9915fb1b1ba69 AS pushword_base

WORKDIR /app

# git: pushword/flat commits content. brotli: the static generator shells out to it.
# The four image binaries: spatie/image-optimizer's chain, used on every derivative.
RUN apt-get update && apt-get upgrade -y && apt-get install --no-install-recommends -y \
		brotli \
		gifsicle \
		git \
		libjpeg-turbo-progs \
		optipng \
		pngquant \
		webp \
	&& rm -rf /var/lib/apt/lists/*

# Install PECL from a verified PEAR release before install-php-extensions
# tries to bootstrap it from the unversioned download on pear.php.net.
RUN curl -fsSL https://raw.githubusercontent.com/pear/pearweb_phars/72aa5f771f56aaf826641b21159453f993e44450/install-pear-nozlib.phar -o /tmp/install-pear.phar \
	&& echo 'a71349da29f1a6e3f0792695b167e582375a93c70c0e9d35e7c4675697c5f039  /tmp/install-pear.phar' | sha256sum -c - \
	&& php -n /tmp/install-pear.phar -d /usr/local/lib/php -b /usr/local/bin \
	&& rm /tmp/install-pear.phar \
	&& pecl version

# curl, dom, fileinfo, iconv, libxml, opcache, pdo, pdo_sqlite and sqlite3
# already ship with the base image; this is the rest of what /installation asks for.
# imagick makes ImageReader pick a driver faster than gd without needing FFI.
# Pin the upstream APCu and Imagick revisions compatible with PHP 8.6.
# PECL rejects the hyphen in APCu's development version metadata.
RUN apcu_src=$(mktemp -d) \
	&& curl -fsSL https://codeload.github.com/krakjoe/apcu/tar.gz/5f76aa6322da038885e4eeb2b59f9708a4266206 -o "$apcu_src/source.tar.gz" \
	&& tar -xzf "$apcu_src/source.tar.gz" -C "$apcu_src" --strip-components=1 \
	&& sed -i 's/<release>5\.1\.29-dev<\/release>/<release>5.1.29dev<\/release>/' "$apcu_src/package.xml" \
	&& install-php-extensions \
		@composer \
		"$apcu_src" \
		bcmath \
		exif \
		gd \
		Imagick/imagick@892c82d3ae3cbdc88d7949e0bab089f64313ed86 \
		intl \
		pdo_pgsql \
		soap \
		zip \
	&& rm -rf "$apcu_src"

# Pushword needs mbstring, and the monolith's libvips driver requires FFI.
RUN install-php-extensions mbstring ffi

COPY --from=frankenphp_builder /patched/frankenphp /usr/local/bin/frankenphp
RUN setcap cap_net_bind_service=+ep /usr/local/bin/frankenphp

# The same Caddyfile a native `frankenphp run` uses: the container only overrides its
# placeholders through the environment.
COPY --link Caddyfile /etc/frankenphp/Caddyfile
COPY --link docker/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

ENV CADDY_ADMIN="localhost:2019" \
	CADDY_SERVER_NAME=":80"

ENTRYPOINT ["docker-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
	CMD php -r 'exit(false === @file_get_contents("http://localhost:2019/metrics") ? 1 : 0);'


# --- Development -------------------------------------------------------------------
# The project is bind-mounted (see compose.override.yaml), so nothing is copied in.
# Runs as root: a bind mount keeps its host ownership, and matching uids inside the
# container is not worth the trouble for a dev box.

FROM pushword_base AS pushword_dev

ENV APP_ENV=dev XDEBUG_MODE=off

COPY --link docker/php.dev.ini /usr/local/etc/php/conf.d/pushword.ini

# Xdebug 3.6.0alpha1 adds PHP 8.6 support.
RUN install-php-extensions xdebug/xdebug@653e0443683790877b99e4e7a8adedf84b8e298b


# --- Production --------------------------------------------------------------------

FROM pushword_base AS pushword_builder

COPY --link composer.* symfony.* ./

# --no-scripts: post-autoload-dump boots the kernel to run pending bundle installers,
# which needs a database. The entrypoint does that at boot instead.
RUN composer install --no-cache --prefer-dist --no-dev --no-scripts --no-progress --no-autoloader

COPY --link . ./

RUN composer dump-autoload --classmap-authoritative --no-dev --no-scripts


FROM pushword_base AS pushword_prod

ENV APP_ENV=prod

COPY --link docker/php.prod.ini /usr/local/etc/php/conf.d/pushword.ini
COPY --from=pushword_builder --link /app /app

# Everything Pushword writes at runtime. Four of these are the volumes compose.prod.yaml
# declares, and creating them here owned by www-data is what makes a *fresh* named
# volume writable: Docker seeds an empty volume from the image directory, ownership
# included. public/bundles is not a volume — it is the symlink tree `assets:install`
# rebuilds at every boot, and /app itself stays root-owned.
RUN set -eux; \
	mkdir -p var media public/media public/bundles static; \
	chown -R www-data:www-data var media public/media public/bundles static; \
	# Caddy's own state — TLS certificates and its autosaved config — is root-owned in
	# the upstream image. Without this, automatic HTTPS has nowhere to store a
	# certificate and every boot logs a permission error.
	chown -R www-data:www-data /data /config

USER www-data
