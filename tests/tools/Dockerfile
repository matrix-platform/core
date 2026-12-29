# 測試專用映像，由 test.sh 建立。core 與 PHPUnit 的相依套件裝在映像裡，composer.json 有修改時自動重裝。
#
# core 是套件，不鎖定相依版本：裝的是建立映像當時，這個 PHP 版本可用的最新版。要更新時以 docker build --no-cache 重建。
ARG PHP=8.5
FROM php:${PHP}-cli

# 7.4 的 Debian 11 已從 deb.debian.org 下架，改用 archive
RUN if grep -q bullseye /etc/os-release; then sed -i 's#deb.debian.org#archive.debian.org#g' /etc/apt/sources.list; fi \
 && apt-get -o Acquire::Check-Valid-Until=false update \
 && apt-get install -y --no-install-recommends libpq-dev libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev \
        postgresql mediainfo git unzip \
 && rm -rf /var/lib/apt/lists/* \
 && ln -s /usr/lib/postgresql/*/bin/* /usr/local/bin/
RUN docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && docker-php-ext-install -j8 pdo_pgsql gd zip exif \
 && pecl install pcov && docker-php-ext-enable pcov \
 && printf 'date.timezone = Asia/Taipei\nmemory_limit = 512M\nerror_reporting = E_ALL\npcov.enabled = 0\n' > /usr/local/etc/php/conf.d/zz-test.ini
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# PHP 7.4 只能裝有安全性公告的舊版套件，不擋下
ENV TZ=Asia/Taipei COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_SECURITY_BLOCKING=1
COPY tests/tools/composer.json tests/tools/composer.lock /opt/phpunit/
RUN composer install -q -d /opt/phpunit
COPY composer.json /opt/core/
RUN composer update -q --no-interaction -d /opt/core

ENV MATRIX_VENDOR=/opt/core/vendor PHPUNIT_VENDOR=/opt/phpunit/vendor
WORKDIR /app
