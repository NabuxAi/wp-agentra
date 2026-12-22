#!/usr/bin/env bash
# ==============================================================================
# راه‌اندازی و دیپلوی DigiWP روی سرور ایران
# استفاده: ./deploy/setup-iran.sh <ssh-host>
#
# هشدار: پوشهٔ /opt/digiwp با نسخهٔ همین مخزن یکی می‌شود (rsync --delete).
# هر فایلی که فقط روی سرور ویرایش شده باشد از بین می‌رود؛ فقط .env حفظ می‌شود.
# ==============================================================================
set -euo pipefail

REMOTE_HOST="${1:?نام SSH سرور را بدهید: ./deploy/setup-iran.sh <ssh-host>}"
TARGET_DIR="/opt/digiwp"
# rsync از ریشهٔ مخزن اجرا شود، نه از هر پوشه‌ای که اسکریپت صدا زده شده.
cd "$(dirname "$0")/.."

echo "=== ۱. بررسی ارتباط با سرور ایران (${REMOTE_HOST}) ==="
if ! ssh -o BatchMode=yes -o ConnectTimeout=5 "${REMOTE_HOST}" "echo 'اتصال برقرار است.'" >/dev/null 2>&1; then
  echo "خطا: امکان اتصال به ${REMOTE_HOST} وجود ندارد. لطفا تنظیمات SSH یا وضعیت سرور را بررسی کنید."
  exit 1
fi
echo "✓ اتصال SSH به سرور تأیید شد."

echo "=== ۲. ایجاد دایرکتوری مقصد در سرور (${TARGET_DIR}) ==="
ssh "${REMOTE_HOST}" "mkdir -p ${TARGET_DIR}"

echo "=== ۳. همگام‌سازی فایل‌های پروژه به سرور ==="
rsync -avz --delete \
  --exclude '.git' \
  --exclude '.env*' \
  --exclude 'node_modules' \
  --exclude 'dist' \
  --exclude '.cache' \
  --exclude '.system_generated' \
  --exclude '.gemini' \
  --exclude 'brain' \
  ./ "${REMOTE_HOST}:${TARGET_DIR}/"

echo "=== ۴. بررسی و ساخت فایل محیطی .env در صورت نیاز ==="
ssh "${REMOTE_HOST}" "bash -s" << 'EOF'
set -euo pipefail
cd /opt/digiwp

if [ ! -f .env ]; then
  echo "فایل .env یافت نشد. در حال ایجاد از روی نمونه ایران..."
  (umask 077 && cp deploy/iran-env.example .env && chmod 600 .env)
  for name in AUTH_SECRET POSTGRES_PASSWORD DEMO_DB_PASSWORD DEMO_DB_ROOT_PASSWORD; do
    sed -i "s/^${name}=\$/${name}=$(openssl rand -hex 24)/" .env
  done
  echo "فایل .env با رمزهای تصادفی ساخته شد."
else
  echo "فایل .env از قبل موجود است و حفظ شد."
fi
EOF

echo "=== ۵. ساخت و اجرای کانتینرها روی سرور ایران ==="
ssh "${REMOTE_HOST}" "bash -s" << 'EOF'
set -euo pipefail
cd /opt/digiwp

# بررسی وجود شبکه coolify برای پروکسی Traefik
if ! docker network inspect coolify >/dev/null 2>&1; then
  echo "ایجاد شبکه داکر coolify..."
  docker network create coolify
fi

echo "در حال بیلد و بالا آوردن کانتینرهای استک ایران..."
docker compose -f docker-compose.iran.yaml up -d --build

echo "بررسی وضعیت کانتینرها:"
docker compose -f docker-compose.iran.yaml ps
EOF

echo "=== ۶. بررسی صحت اجرای سرویس (Health Check) ==="
ssh "${REMOTE_HOST}" "bash -s" << 'EOF'
set -euo pipefail
echo "صبر برای بالا آمدن کامل API و دیتابیس..."
for i in $(seq 1 15); do
  if docker exec digiwp-iran-server node -e "fetch('http://127.0.0.1:8787/health').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))" >/dev/null 2>&1; then
    echo "✓ سرور واسط و API در وضعیت سالم (Healthy) هستند."
    exit 0
  fi
  sleep 2
done
echo "هشدار: سرور هنوز در حال آماده‌سازی است. لاگ‌ها را بررسی کنید:"
docker logs digiwp-iran-server --tail 20
EOF

echo "=============================================================================="
echo "استقرار با موفقیت به پایان رسید!"
echo "نشانی پنل هاب: https://wp.nabuxai.ir"
echo "نشانی API واسط: https://wp.nabuxai.ir/api/health"
echo "نشانی وردپرس دمو: https://demo.wp.nabuxai.ir"
echo "=============================================================================="
