#!/bin/bash
set -euo pipefail

# ──────────────────────────────────────────────────────────────────────────────
# DEV SERVER MANAGER - SIP-Gaji (Backend Laravel + Frontend Vue/Vite)
# Usage:
#   ./dev.sh start     # Jalankan backend & frontend (default)
#   ./dev.sh stop      # Hentikan backend & frontend
#   ./dev.sh restart   # Restart backend & frontend
#   ./dev.sh status    # Cek status backend, frontend, dan MySQL
#   ./dev.sh logs      # Lihat log (opsional: logs backend | logs frontend | logs queue)
#   ./dev.sh queue     # Jalankan Laravel queue worker (opsional: stop)
# ──────────────────────────────────────────────────────────────────────────────

ROOT_DIR="$(cd "$(dirname "$0")" && pwd)"
BACKEND_DIR="$ROOT_DIR/dashboard-pw-backend"
FRONTEND_DIR="$ROOT_DIR/dashboard-pw-frontend"
RUN_DIR="$ROOT_DIR/.run"

BACKEND_PID_FILE="$RUN_DIR/backend.pid"
FRONTEND_PID_FILE="$RUN_DIR/frontend.pid"
QUEUE_PID_FILE="$RUN_DIR/queue.pid"
BACKEND_LOG="$RUN_DIR/backend.log"
FRONTEND_LOG="$RUN_DIR/frontend.log"
QUEUE_LOG="$RUN_DIR/queue.log"

BACKEND_HOST="127.0.0.1"
BACKEND_PORT="8000"
FRONTEND_PORT="5173"

# Pastikan binary php/npm tersedia (termasuk Kettle runtime)
if [ -d "$HOME/.kettle/bin" ]; then
    export PATH="$HOME/.kettle/bin:$PATH"
fi

mkdir -p "$RUN_DIR"

require_cmd() {
    if ! command -v "$1" >/dev/null 2>&1; then
        echo "❌ Perintah '$1' tidak ditemukan di PATH."
        exit 1
    fi
}

is_port_listening() {
    local port="$1"
    lsof -iTCP:"$port" -sTCP:LISTEN -t >/dev/null 2>&1
}

is_pid_running() {
    local pid_file="$1"
    if [ -f "$pid_file" ]; then
        local pid
        pid="$(cat "$pid_file")"
        if [ -n "$pid" ] && kill -0 "$pid" >/dev/null 2>&1; then
            return 0
        fi
    fi
    return 1
}

kill_by_port() {
    local port="$1"
    local pids
    pids="$(lsof -iTCP:"$port" -sTCP:LISTEN -t 2>/dev/null || true)"
    if [ -n "$pids" ]; then
        echo "$pids" | xargs kill 2>/dev/null || true
        sleep 1
        pids="$(lsof -iTCP:"$port" -sTCP:LISTEN -t 2>/dev/null || true)"
        if [ -n "$pids" ]; then
            echo "$pids" | xargs kill -9 2>/dev/null || true
        fi
    fi
}

stop_service() {
    local name="$1"
    local pid_file="$2"
    local port="$3"
    local stopped=0

    if [ -f "$pid_file" ]; then
        local pid
        pid="$(cat "$pid_file")"
        if [ -n "$pid" ] && kill -0 "$pid" >/dev/null 2>&1; then
            # Hentikan proses beserta child process-nya
            pkill -P "$pid" 2>/dev/null || true
            kill "$pid" 2>/dev/null || true
            sleep 1
            if kill -0 "$pid" >/dev/null 2>&1; then
                pkill -9 -P "$pid" 2>/dev/null || true
                kill -9 "$pid" 2>/dev/null || true
            fi
            stopped=1
        fi
        rm -f "$pid_file"
    fi

    if is_port_listening "$port"; then
        kill_by_port "$port"
        stopped=1
    fi

    if [ "$stopped" -eq 1 ]; then
        echo "🛑 $name dihentikan."
    else
        echo "ℹ️  $name sedang tidak berjalan."
    fi
}

wait_for_port() {
    local port="$1"
    local timeout="${2:-15}"
    local i=0
    while [ "$i" -lt "$timeout" ]; do
        if is_port_listening "$port"; then
            return 0
        fi
        sleep 1
        i=$((i + 1))
    done
    return 1
}

check_mysql() {
    if is_port_listening 3306; then
        echo "✅ MySQL aktif di port 3306."
    else
        echo "⚠️  MySQL tidak terdeteksi di port 3306. Pastikan MySQL sudah berjalan agar backend dapat mengakses database."
    fi
}

start_backend() {
    if is_pid_running "$BACKEND_PID_FILE" || is_port_listening "$BACKEND_PORT"; then
        echo "ℹ️  Backend sudah berjalan di http://$BACKEND_HOST:$BACKEND_PORT"
        return 0
    fi

    echo "🚀 Menjalankan Backend (Laravel)..."
    (
        cd "$BACKEND_DIR"
        nohup php artisan serve --host="$BACKEND_HOST" --port="$BACKEND_PORT" >"$BACKEND_LOG" 2>&1 &
        echo $! >"$BACKEND_PID_FILE"
    )

    if wait_for_port "$BACKEND_PORT" 15; then
        echo "✅ Backend aktif: http://$BACKEND_HOST:$BACKEND_PORT (log: .run/backend.log)"
    else
        echo "❌ Backend gagal start dalam 15 detik. Cek log: $BACKEND_LOG"
        tail -n 20 "$BACKEND_LOG" || true
        return 1
    fi
}

start_frontend() {
    if is_pid_running "$FRONTEND_PID_FILE" || is_port_listening "$FRONTEND_PORT"; then
        echo "ℹ️  Frontend sudah berjalan di http://localhost:$FRONTEND_PORT"
        return 0
    fi

    echo "🚀 Menjalankan Frontend (Vue + Vite)..."
    (
        cd "$FRONTEND_DIR"
        nohup npm run dev >"$FRONTEND_LOG" 2>&1 &
        echo $! >"$FRONTEND_PID_FILE"
    )

    if wait_for_port "$FRONTEND_PORT" 20; then
        echo "✅ Frontend aktif: http://localhost:$FRONTEND_PORT (log: .run/frontend.log)"
    else
        echo "❌ Frontend gagal start dalam 20 detik. Cek log: $FRONTEND_LOG"
        tail -n 20 "$FRONTEND_LOG" || true
        return 1
    fi
}

cmd_start() {
    require_cmd php
    require_cmd npm
    check_mysql
    start_backend
    start_frontend
    echo ""
    echo "🎉 SIP-Gaji siap digunakan!"
    echo "   Frontend : http://localhost:$FRONTEND_PORT"
    echo "   Backend  : http://$BACKEND_HOST:$BACKEND_PORT"
}

cmd_stop() {
    stop_service "Frontend" "$FRONTEND_PID_FILE" "$FRONTEND_PORT"
    stop_service "Backend" "$BACKEND_PID_FILE" "$BACKEND_PORT"
}

cmd_restart() {
    cmd_stop
    sleep 1
    cmd_start
}

cmd_status() {
    if is_port_listening 3306; then
        echo "MySQL    : ✅ RUNNING (port 3306)"
    else
        echo "MySQL    : ⛔ STOPPED (port 3306)"
    fi

    if is_port_listening "$BACKEND_PORT"; then
        echo "Backend  : ✅ RUNNING (http://$BACKEND_HOST:$BACKEND_PORT)"
    else
        echo "Backend  : ⛔ STOPPED"
    fi

    if is_port_listening "$FRONTEND_PORT"; then
        echo "Frontend : ✅ RUNNING (http://localhost:$FRONTEND_PORT)"
    else
        echo "Frontend : ⛔ STOPPED"
    fi
}

cmd_queue() {
    local sub="${1:-start}"
    if [ "$sub" = "stop" ]; then
        if [ -f "$QUEUE_PID_FILE" ]; then
            local pid
            pid="$(cat "$QUEUE_PID_FILE")"
            if [ -n "$pid" ] && kill -0 "$pid" >/dev/null 2>&1; then
                pkill -P "$pid" 2>/dev/null || true
                kill "$pid" 2>/dev/null || true
                echo "🛑 Queue worker dihentikan."
            else
                echo "ℹ️  Queue worker sedang tidak berjalan."
            fi
            rm -f "$QUEUE_PID_FILE"
        else
            echo "ℹ️  Queue worker sedang tidak berjalan."
        fi
        return 0
    fi

    require_cmd php
    if is_pid_running "$QUEUE_PID_FILE"; then
        echo "ℹ️  Queue worker sudah berjalan."
        return 0
    fi

    echo "🚀 Menjalankan Laravel Queue Worker..."
    (
        cd "$BACKEND_DIR"
        nohup php artisan queue:work --tries=3 >"$QUEUE_LOG" 2>&1 &
        echo $! >"$QUEUE_PID_FILE"
    )
    echo "✅ Queue worker aktif (log: .run/queue.log)"
}

cmd_logs() {
    local target="${1:-all}"
    case "$target" in
        backend)
            touch "$BACKEND_LOG"
            tail -f "$BACKEND_LOG"
            ;;
        frontend)
            touch "$FRONTEND_LOG"
            tail -f "$FRONTEND_LOG"
            ;;
        queue)
            touch "$QUEUE_LOG"
            tail -f "$QUEUE_LOG"
            ;;
        all)
            touch "$BACKEND_LOG" "$FRONTEND_LOG"
            tail -f "$BACKEND_LOG" "$FRONTEND_LOG"
            ;;
        *)
            echo "Penggunaan: ./dev.sh logs [backend|frontend|queue]"
            exit 1
            ;;
    esac
}

ACTION="${1:-start}"
case "$ACTION" in
    start)   cmd_start ;;
    stop)    cmd_stop ;;
    restart) cmd_restart ;;
    status)  cmd_status ;;
    queue)   cmd_queue "${2:-start}" ;;
    logs)    cmd_logs "${2:-all}" ;;
    *)
        echo "Penggunaan: ./dev.sh {start|stop|restart|status|queue [start|stop]|logs [backend|frontend|queue]}"
        exit 1
        ;;
esac
