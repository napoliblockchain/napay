#!/usr/bin/env bash
# Real Chrome interaction against a synthetic static fixture; no login or database.
set -euo pipefail
umask 077
root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd -P)
vendor=${NAPAY_TEST_VENDOR:-$root/vendor}
image=${NAPAY_UI_PHP_IMAGE:-napay/napay:dev}
chrome=${NAPAY_CHROME_PATH:-$(command -v google-chrome || true)}
[[ -d $vendor && -x $chrome ]] || { echo 'A compatible test vendor and local Chrome are required.' >&2; exit 1; }
work=$(mktemp -d)
run="payment-search-$RANDOM-$$"
cleanup() { docker rm -f "$run" >/dev/null 2>&1 || true; docker network rm "$run" >/dev/null 2>&1 || true; rm -rf -- "$work"; }
trap cleanup EXIT
mkdir "$work/output"
docker run --rm --user "$(id -u):$(id -g)" --network none --read-only \
    --tmpfs /tmp:rw,nosuid,nodev,size=32m -v "$root:/app:ro" -v "$vendor:/vendor:ro" \
    -v "$work/output:/fixture" -e NAPAY_TEST_VENDOR=/vendor -e NAPAY_UI_OUTPUT=/fixture \
    --entrypoint php "$image" /app/tests/ui/payment-search.php
# Only this fixture receives the browser assertions; the application view has no custom JS.
sed -i 's|</body>|<script src="/payment-search-browser.js"></script></body>|' "$work/output/payment.html"
cp "$root/tests/ui/payment-search-browser.js" "$work/output/payment-search-browser.js"
docker network create --internal "$run" >/dev/null
docker run -d --name "$run" --user "$(id -u):$(id -g)" --network "$run" \
    --read-only --cap-drop ALL --security-opt no-new-privileges --memory 128m --pids-limit 32 \
    --tmpfs /tmp:rw,nosuid,nodev,size=16m -v "$work/output:/fixture:ro" \
    --entrypoint php "$image" -S 0.0.0.0:8080 -t /fixture >/dev/null
address=$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$run")
for width in 1280 390; do
    timeout 30 "$chrome" --headless --no-sandbox --disable-gpu --disable-dev-shm-usage \
        --disable-background-networking --disable-component-update --disable-sync --no-first-run --no-proxy-server \
        --host-resolver-rules="MAP * ~NOTFOUND, EXCLUDE $address, EXCLUDE 127.0.0.1, EXCLUDE localhost" \
        --user-data-dir="$work/chrome-$width" --window-size="$width,900" \
        --virtual-time-budget=4000 --dump-dom "http://$address:8080/payment.html" \
        > "$work/result-$width.html" 2> "$work/chrome-$width.log"
    if ! grep -q 'data-payment-search-result="pass"' "$work/result-$width.html"; then
        grep -o 'data-payment-search-error="[^"]*"' "$work/result-$width.html" >&2 || true
        echo "FAIL: browser search at width $width" >&2; exit 1
    fi
    actual=$(grep -o 'data-payment-search-viewport="[0-9]*"' "$work/result-$width.html" | cut -d'"' -f2)
    printf 'PASS: browser search, keyboard, submitted ID, XSS and viewport (requested %s, actual %spx)\n' "$width" "$actual"
done
