# Read by the start scripts, before the setup.
#
# The setup and some pages of the app write to .env. That file is gone when the container is replaced, for
# example by an update, so it is kept on the volume with the uploads and the app only has a link to it.

settings=storage/app/uploads/.env

# With APP_INSTALLED in the environment, all settings come from there, as in the Helm chart
if [ "$APP_INSTALLED" != "true" ]; then
    # A .env with a key is that link already, or it is on a volume itself
    if ! grep -q '^APP_KEY=.' .env; then
        # The link leads nowhere after an older backup of the uploads was put back, so .env can't always be copied
        [ -e "$settings" ] || cp .env "$settings" 2> /dev/null || cp docker/files/html/.env "$settings"
        ln -sf "$settings" .env || true # it is mounted, and gets its key from the setup
    fi

    # Only the setup may install the app. Whoever opens the web installer sees the database password and can
    # become the admin, so it must stay closed even when the settings are lost.
    if [ ! "$do_setup" ] && [ "$LIBRE_ACCOUNTING_SETUP" != "true" ] && ! grep -q '^APP_INSTALLED=true' .env; then
        echo "There are no settings from a setup, so new ones are used. If this installation was set up before," \
            "links in emails that it has sent stop working. If it is new, start it once with" \
            "LIBRE_ACCOUNTING_SETUP=true." >&2

        new_settings="$(
            grep -vE '^(APP_INSTALLED|APP_LOCALE|DB_DATABASE)=' .env
            echo "APP_INSTALLED=true"
            echo "APP_LOCALE=${LOCALE:-en-US}"
            echo "DB_DATABASE=${DB_NAME:-$DB_DATABASE}"
            grep -q '^APP_KEY=.' .env || echo "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)"
        )"
        printf '%s\n' "$new_settings" > .env
    fi
fi
