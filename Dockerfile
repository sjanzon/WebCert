FROM php:8.3-apache

# The openssl extension is already included in the official PHP image.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public \
    WEBCERT_DATA=/data

RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'date.timezone=${TZ}\nexpose_php=Off\nupload_max_filesize=16M\npost_max_size=17M\n' > "$PHP_INI_DIR/conf.d/webcert.ini" \
    && mkdir -p /data && chown www-data:www-data /data && chmod 700 /data

ENV TZ=Europe/Berlin

COPY --chown=www-data:www-data public/ /var/www/html/public/
COPY --chown=www-data:www-data src/ /var/www/html/src/

# CA, certificates and password hash – always persist this as a volume
VOLUME /data

EXPOSE 80
