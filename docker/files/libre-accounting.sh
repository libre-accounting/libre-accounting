#!/bin/bash -e

a2enmod rewrite

do_start=
do_shell=
do_setup=

while [ $# -gt 0 ]; do
    case "$1" in
        --start)
            do_start=true
            ;;
        --shell)
            do_start=false
            do_shell=true
            ;;
        --setup)
            do_setup=true
            do_start=true
            ;;
    esac
    shift
done

mkdir -p storage/framework/{sessions,views,cache}
mkdir -p storage/app/uploads

. /usr/local/bin/libre-accounting-settings.sh

if [ "$do_setup" -o "$LIBRE_ACCOUNTING_SETUP" == "true" ]; then
    retry_for=30
    retry_interval=5
    while sleep $retry_interval; do
        if php artisan install \
            --db-connection=${DB_CONNECTION:-mysql} \
            --db-host=$DB_HOST \
            --db-port=$DB_PORT \
            --db-name=$DB_NAME \
            --db-username=$DB_USERNAME \
            "--db-password=$DB_PASSWORD" \
            --db-prefix=$DB_PREFIX \
            "--company-name=$COMPANY_NAME" \
            "--company-email=$COMPANY_EMAIL" \
            "--admin-email=$ADMIN_EMAIL" \
            "--admin-password=$ADMIN_PASSWORD" \
            "--locale=$LOCALE" --no-interaction; then break
        else
            if [ $retry_for -le 0 ]; then
                echo "Unable to find database!" >&2
                exit 1
            fi
            (( retry_for -= retry_interval ))
        fi
    done
else
    unset COMPANY_NAME COMPANY_EMAIL ADMIN_EMAIL ADMIN_PASSWORD
fi

chmod -R u=rwX,g=rX,o=rX storage bootstrap/cache
chown -R www-data:root storage bootstrap/cache

# .env and robots.txt are (re)written by the installer as root; only touch
# them if they exist so a first boot before install doesn't fail here.
for f in .env robots.txt; do
    if [ -e "$f" ]; then
        chmod u=rw,g=r,o=r "$f"
        chown www-data:root "$f"
    fi
done

# It has passwords in it, and the uploads may be in a folder of the host
[ ! -e .env ] || chmod o= .env

if [ "$do_start" ]; then
    exec docker-php-entrypoint apache2-foreground
elif [ "$do_shell" ]; then
    exec /bin/bash -li
fi
