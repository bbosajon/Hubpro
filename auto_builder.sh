set -e

rm -rf package
rm -f storage/install.zip
rm -f storage/update.zip
rsync -av --exclude '/.env' --exclude '/auto_builder.sh' --exclude '/vendor/' --exclude '/.git/' --exclude '/.idea/' --exclude '/package/' ./ ./package

cd package
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
php artisan passport:keys

mkdir -p storage/framework/{sessions,views,cache}
chmod -R 775 storage/framework

php artisan prepare:installable
chmod -R 755 .
zip -r ../storage/install.zip .

php artisan prepare:updatable
rm -rf installation
rm -rf storage
rm .env
zip -r ../storage/update.zip .

pwd

cd ../
rm -rf package

