#!/bin/sh
# Start an OpenCode server inside a prepared container, wait for *real* readiness
# (the configured provider has resolved, not merely that the HTTP port answers),
# then print the effective configuration facts the authority experiments compare.
#
# Env: PORT, PW, plus whatever OPENCODE_* / provider key vars the caller sets.
PORT=${PORT:-4400}
PW=${PW:-probe-password}
BIN=${BIN:-/opt/factory/bin/opencode}
WANT_PROVIDER=${WANT_PROVIDER:-sim}

"$BIN" serve --hostname 127.0.0.1 --port "$PORT" > /tmp/probe-$PORT.log 2>&1 &
SRV=$!
S=$(date +%s%3N)
READY=timeout
for i in $(seq 1 120); do
  kill -0 $SRV 2>/dev/null || { echo "SERVER_DIED"; cat /tmp/probe-$PORT.log; exit 1; }
  P=$(curl -s -m2 -u "opencode:$PW" "http://127.0.0.1:$PORT/api/provider" 2>/dev/null)
  case "$P" in *"\"$WANT_PROVIDER\""*) READY=$(( $(date +%s%3N) - S )); break;; esac
  sleep 0.25
done
echo "READY_MS: $READY"
Q() { curl -s -m5 -u "opencode:$PW" "http://127.0.0.1:$PORT$1"; }
echo "DEFAULT_MODEL: $(Q /api/model/default | head -c 220)"
echo "PROVIDERS: $(Q /api/provider | tr ',' '\n' | grep -E '"id"|baseURL' | tr '\n' ' ')"
echo "AGENT_IDS: $(Q /api/agent | tr ',' '\n' | grep '"id"' | tr '\n' ' ')"
echo "PRIMARY_AGENT: $(Q /api/agent/factory-primary | head -c 400)"
echo "CONFIG_SOURCES: $(Q /api/config | tr ',' '\n' | grep -E '"type"|"path"' | tr '\n' ' ')"
kill -TERM $SRV 2>/dev/null
