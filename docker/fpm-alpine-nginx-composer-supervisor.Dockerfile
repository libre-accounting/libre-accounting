FROM php:8.3-fpm-alpine

# Arguments defined in docker-compose.yml
ARG LIBRE_ACCOUNTING_DOCKERFILE_VERSION=0.1
ARG SUPPORTED_LOCALES="en_US.UTF-8"

# Add Dependencies
RUN apk add --update --no-cache \
    gcc \
    g++ \
    make \
    python3 \
    supervisor \
    vim \
    bash \
    libstdc++ \
    git \
    nginx

# Node 24 from the official image, as the other Dockerfiles use. Alpine's
# nodejs package moved to 26, where laravel-mix's bundled yargs 17 fails to
# load ("require is not defined in ES module scope"). libstdc++ above is the
# binary's runtime dependency.
COPY --from=node:24-alpine /usr/local/bin/node /usr/local/bin/node
COPY --from=node:24-alpine /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

# Install PHP Extensions
RUN chmod +x /usr/local/bin/install-php-extensions && sync && \
    install-php-extensions gd zip intl imap xsl pgsql opcache bcmath mysqli pdo_mysql pdo_pgsql pdo_sqlite redis

# Configure Extension
RUN docker-php-ext-configure \
    opcache --enable-opcache

# Installing composer
RUN curl -sS https://getcomposer.org/installer -o composer-setup.php
RUN php composer-setup.php --install-dir=/usr/local/bin --filename=composer
RUN rm -rf composer-setup.php

# Clear npm proxy
RUN npm config rm proxy
RUN npm config rm https-proxy

# Setup Working Dir
WORKDIR /var/www/html

COPY . .
RUN chown -R www-data:www-data /var/www/html
USER www-data
RUN composer prod
RUN npm install
RUN npm run prod

COPY docker/files/libre-accounting-php-fpm-nginx-supervisord.sh /usr/local/bin/libre-accounting-php-fpm-nginx-supervisord.sh
COPY docker/files/php-fpm-tuning.conf /usr/local/etc/php-fpm.d/zz-tuning.conf
COPY docker/files/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/files/html /var/www/html

USER root

COPY docker/files/php.ini /usr/local/etc/php/php.ini
# Ship our nginx config (worker as www-data, request bodies buffered under /tmp).
# The stock default client_body_temp_path (/var/lib/nginx/tmp) is not writable
# by www-data, so file-upload POSTs failed with "Permission denied" and nginx
# returned 500 before PHP ran.
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
RUN mkdir -p /tmp/nginx_client_body /tmp/nginx_proxy /tmp/nginx_fastcgi \
 && chown -R www-data:www-data /tmp/nginx_client_body /tmp/nginx_proxy /tmp/nginx_fastcgi

# Set ownership/permissions once at build time (cached layer) instead of on
# every container start. The late COPYs above land as root, so this needs to
# run after them.
RUN chown -R www-data:root /var/www/html \
 && chmod -R u=rwX,g=rX,o=rX /var/www/html

EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/libre-accounting-php-fpm-nginx-supervisord.sh"]
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
