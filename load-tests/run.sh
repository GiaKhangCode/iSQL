#!/usr/bin/env bash
# Chạy một lượt đo: ./run.sh <tên> [BIẾN=giá_trị ...]. Ghi kết quả và mức CPU/RAM vào results/.
set -eu
export MSYS_NO_PATHCONV=1
here="$(cd "$(dirname "$0")" && (pwd -W 2>/dev/null || pwd))"
name="$1"; shift
mkdir -p "$here/results"
env_args=()
for pair in "$@"; do env_args+=(-e "$pair"); done

stats="$here/results/$name.stats.txt"
: > "$stats"
( while true; do docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' >> "$stats"; done ) &
sampler=$!
trap 'kill $sampler 2>/dev/null || true' EXIT

docker run --rm --name isql_k6 --network docker_isql_network \
  -v "$here:/scripts:ro" -v "$here/../backend/storage/app/loadtest.json:/data.json:ro" \
  "${env_args[@]}" grafana/k6:latest run --quiet /scripts/isql.js > "$here/results/$name.txt" 2>&1 || true

kill $sampler 2>/dev/null || true
grep -E "t_[a-z_]+\.|failures|sql_answers|http_reqs|http_req_failed|dropped_iterations|level=warning" "$here/results/$name.txt" | cut -c1-220 | head -40
echo "--- CPU % cao nhất / trung bình (4 nhân = 400%)"
awk '{c=$2; sub(/%/,"",c); s[$1]+=c; n[$1]++; if (c+0>m[$1]) m[$1]=c+0; mem[$1]=$3}
     END {for (k in s) if (k ~ /^isql/) printf "%s max=%.0f avg=%.0f mem=%s\n", k, m[k], s[k]/n[k], mem[k]}' "$stats" | sort
