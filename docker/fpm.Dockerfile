FROM node:24-alpine AS node

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm install
COPY resources resources
COPY public public
COPY webpack.mix.js tailwind.config.js presets.js ./
RUN npm run production

FROM php:8.3-fpm AS php

# Arguments defined in docker-compose.yml
ARG LIBRE_ACCOUNTING_DOCKERFILE_VERSION=0.1
ARG SUPPORTED_LOCALES="en_US.UTF-8"

RUN apt-get update \
   && apt-get -y upgrade --no-install-recommends \
   && apt-get install -y \
   build-essential \
   imagemagick \
   libfreetype-dev \
   libicu-dev \
   libjpeg62-turbo-dev \
   libjpeg-dev \
   libmcrypt-dev \
   libonig-dev \
   libpng-dev \
   libpq-dev \
   libsqlite3-dev \
   libssl-dev \
   libxml2-dev \
   libxrender1 \
   libzip-dev \
   locales \
   openssl \
   unzip \
   zip \
   zlib1g-dev \
   --no-install-recommends \
   && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN for locale in ${SUPPORTED_LOCALES}; do \
   sed -i 's/^# '"${locale}/${locale}/" /etc/locale.gen; done \
   && locale-gen

RUN docker-php-ext-configure gd \
   --with-freetype \
   --with-jpeg \
   && docker-php-ext-install -j$(nproc) \
   gd \
   bcmath \
   intl \
   mbstring \
   pcntl \
   pdo \
   pdo_mysql \
   pdo_pgsql \
   pdo_sqlite \
   zip \
   && pecl install redis \
   && docker-php-ext-enable redis

WORKDIR /var/www/html
# Install PHP dependencies first so this layer is cached across source changes
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --prefer-dist --no-interaction
# Now copy the application source and finish the composer setup
COPY . /var/www/html
RUN composer dump-autoload --optimize
# Copy node dependencies
COPY --from=node /app/public/js /var/www/html/public/js

COPY docker/files/libre-accounting-php-fpm.sh docker/files/libre-accounting-settings.sh /usr/local/bin/
COPY docker/files/php-fpm-tuning.conf /usr/local/etc/php-fpm.d/zz-tuning.conf
COPY docker/files/php.ini /usr/local/etc/php/php.ini
COPY docker/files/html /var/www/html

# Set ownership/permissions once at build time (cached layer) instead of on
# every container start.
RUN chown -R www-data:root /var/www/html \
 && chmod -R u=rwX,g=rX,o=rX /var/www/html

EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/libre-accounting-php-fpm.sh"]
CMD ["--start"]
