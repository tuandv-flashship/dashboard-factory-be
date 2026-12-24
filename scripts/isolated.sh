#!/usr/bin/env bash
# Chạy backend cô lập trong container dùng một lần: SQLite, khoá sinh tạm,
# mọi kết nối MySQL/Redis/fplatform/mail bị ghi đè sang chỗ trống. Không dùng cho production.
#
#   bash scripts/isolated.sh install             # composer install (giữ nguyên composer.lock)
#   bash scripts/isolated.sh test [phpunit args] # phpunit, không nối mạng
#   bash scripts/isolated.sh artisan <args>      # artisan, không nối mạng, DB trống trong bộ nhớ
#   bash scripts/isolated.sh serve <port> [origin FE] # API dữ liệu giả ở http://127.0.0.1:<port>
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

image=dashboard-factory-be/isolated:8.4
cmd="${1:-}"
shift || true

# Image chuẩn thiếu bcmath (Hashids cần) và gd (Media cần) nên dựng một lớp mỏng, chỉ lần đầu.
if [[ "$cmd" =~ ^(install|test|artisan|serve)$ ]] && ! docker image inspect "$image" >/dev/null 2>&1; then
    printf 'FROM serversideup/php:8.4-cli\nUSER root\nRUN install-php-extensions bcmath gd\n' | docker build -t "$image" - >&2
fi

keys="$(mktemp -d)"
trap 'rm -rf "$keys"' EXIT
openssl genrsa -out "$keys/private" 2048 2>/dev/null
openssl rsa -in "$keys/private" -pubout -out "$keys/public" 2>/dev/null

# Biến môi trường thật của tiến trình thắng mọi giá trị trong file .env.
base=(docker run --rm --init --memory 2g --cpus 4 -u "$(id -u):$(id -g)"
    -v "$PWD:/var/www/html" -w /var/www/html
    -e "APP_KEY=base64:$(openssl rand -base64 32)"
    -e "PASSPORT_PRIVATE_KEY=$(<"$keys/private")" -e "PASSPORT_PUBLIC_KEY=$(<"$keys/public")"
    -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -e DB_URL=
    -e DB_HOST_FPLATFORM=127.0.0.1 -e DB_PORT_FPLATFORM=1 -e DB_USERNAME_FPLATFORM=none -e DB_PASSWORD_FPLATFORM=
    -e CACHE_STORE=array -e QUEUE_CONNECTION=sync -e SESSION_DRIVER=array -e REDIS_HOST=127.0.0.1
    -e HOME=/tmp -e APP_TIMEZONE=America/Chicago -e MAIL_MAILER=array -e BROADCAST_CONNECTION=log -e TELESCOPE_ENABLED=false -e "FACTORY=${FACTORY:-PD}")

case "$cmd" in
    install)
        # Composer bản mới tự ghi thêm metadata vào lock: giữ nguyên bản trước khi cài.
        cp composer.lock "$keys/composer.lock"
        "${base[@]}" -e APP_ENV=testing --entrypoint composer "$image" install --no-interaction --no-progress "$@"
        cat "$keys/composer.lock" > composer.lock
        ;;
    test)
        "${base[@]}" --network none -e APP_ENV=testing --entrypoint php "$image" vendor/bin/phpunit --no-progress "$@"
        ;;
    artisan)
        "${base[@]}" --network none -e APP_ENV=testing --entrypoint php "$image" artisan "$@"
        ;;
    serve)
        port="${1:?thiếu port}"
        "${base[@]}" -p "127.0.0.1:${port}:8000" -e APP_ENV=isolated -e DB_DATABASE=/tmp/isolated.sqlite \
            -e CACHE_STORE=database -e APP_URL="http://127.0.0.1:${port}" -e API_URL=http://127.0.0.1 \
            -e "CORS_ALLOWED_ORIGINS=${2:-http://127.0.0.1:3000}" --entrypoint sh "$image" -euc '
                touch "$DB_DATABASE"
                CACHE_STORE=array php artisan migrate --force --seed
                CACHE_STORE=array php artisan apiato:seed-deploy
                # SQLite không ép kiểu date/time như MySQL nên phải tự chuẩn hoá ca mẫu.
                php artisan tinker --execute="DB::table(\"shifts\")->update([\"date\" => DB::raw(\"substr(date,1,10)\"), \"start_time\" => \"06:00:00\", \"end_time\" => \"14:00:00\"]);"
                # Migration tạo sẵn một line nên seeder sản xuất tự bỏ qua: xoá rồi seed lại.
                php artisan tinker --execute="DB::table(\"departments\")->delete(); DB::table(\"production_lines\")->delete();"
                php artisan db:seed --force --class="App\Containers\AppSection\Production\Data\Seeders\ProductionSeeder_1"
                client="$(php artisan tinker --execute="\$c = app(\Laravel\Passport\ClientRepository::class)->createPasswordGrantClient(\"isolated\", \"users\", true); echo \"ID=\".\$c->id.\" SECRET=\".\$c->plainSecret;")"
                export CLIENT_WEB_ID="$(echo "$client" | sed -n "s/.*ID=\([^ ]*\) .*/\1/p")"
                export CLIENT_WEB_SECRET="$(echo "$client" | sed -n "s/.*SECRET=\([^ ]*\).*/\1/p")"
                cd public && exec php -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
        ;;
    *)
        sed -n '2,8p' "${BASH_SOURCE[0]}"
        exit 2
        ;;
esac
