FROM php:8.2-apache

# 1. Install system dependencies and PDO MySQL
RUN apt-get update && apt-get install -y \
    supervisor \
    libpng-dev \
    && docker-php-ext-install pdo pdo_mysql

# 2. Enable Apache mod_rewrite
RUN a2enmod rewrite

# 3. Set up the working directory
WORKDIR /var/www/html

# 4. Copy the Supervisor configuration
COPY licensing_data/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# 5. Copy the application code
COPY licensing_data/index.php .
COPY licensing_data/sync.php .

# 6. Create the data directory and set permissions
RUN mkdir -p /var/www/html/data && \
    chown -R www-data:www-data /var/www/html/data

# 7. Expose the web port
EXPOSE 80

# 8. Start Supervisor (which starts Apache + Sync Worker)
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]