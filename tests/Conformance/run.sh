#!/usr/bin/env bash
# Runs the x402-conformance probe (https://github.com/atsp-protocol/x402-conformance)
# against server.php. Everything stays on this machine: the probe has its own
# facilitator, and nothing is paid. Needs PHP, Node 20 or later, and jq.
#
# The results must match exactly, so this also fails when a known failure is gone.
set -euo pipefail
cd "$(dirname "$0")/../.."

# New versions add checks, so read the changelog before you raise this.
version=1.7.1

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT

npm install --prefix "$dir" --ignore-scripts --no-audit --no-fund --silent "x402-conformance-svm@$version"

# probe <name> <response cache: 0|1> <known failures> <not graded> <probe options...>
probe() {
    local name=$1 cache=$2 failed=$3 ungraded=$4
    shift 4
    mkdir "$dir/$name"

    # The exit code is not 0 for a known failure, so the report decides.
    X402_STATE_DIR="$dir/$name" X402_RESPONSE_CACHE=$cache \
        "$dir/node_modules/.bin/x402conf-svm" probe "$@" --network eip155:84532 \
        --start "exec php -d display_errors=0 -S 127.0.0.1:4020 tests/Conformance/server.php" \
        --out "$dir/$name.json" > /dev/null 2> "$dir/$name.log" || true

    echo "== $name"
    [ -s "$dir/$name.json" ] || { cat "$dir/$name.log"; return 1; }
    jq -r '.results[] | "\(.status)\t\(.check)"' "$dir/$name.json"

    jq -e --argjson failed "$failed" --argjson ungraded "$ungraded" \
        '.summary | .checks > 0 and .failed_ids == $failed and .unsupported_ids == $ungraded' \
        "$dir/$name.json" > /dev/null && return

    echo "Expected failed $failed and not graded $ungraded. Details:"
    jq '.results[] | select(.status != "pass")' "$dir/$name.json"
    return 1
}

# R8: the probe counts every 2xx as content. A pending payment gets a 202 without it.
probe enforcer 0 '["R8"]' '[]' \
    --resource http://127.0.0.1:4020/paid \
    --cheap http://127.0.0.1:4020/cheap --expensive http://127.0.0.1:4020/expensive \
    --param 'http://127.0.0.1:4020/items/{id}/premium'

# R2: PaymentResponseCache gives the buyer the same page again, without a second charge.
# R20a and R20c need the payment-identifier extension, which the server does not offer.
probe response-cache 1 '["R2","R8"]' '["R20a","R20c"]' \
    --resource http://127.0.0.1:4020/paid --retry --crash
