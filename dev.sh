#!/bin/zsh
# Local dev helper for Sangu Accounts (portable PHP + MySQL in .devtools)
# Usage: ./dev.sh start | stop | status | mysql | artisan <args> | composer <args>
cd "$(dirname "$0")"
T="$PWD/.devtools"
PHP="$T/bin/php"
case "$1" in
  start)
    if ! "$T/mysql/bin/mysqladmin" --defaults-file="$T/my.cnf" ping >/dev/null 2>&1; then
      (nohup "$T/mysql/bin/mysqld" --defaults-file="$T/my.cnf" >/dev/null 2>&1 &)
      for i in {1..30}; do "$T/mysql/bin/mysqladmin" --defaults-file="$T/my.cnf" ping >/dev/null 2>&1 && break; sleep 1; done
    fi
    echo "MySQL running on 127.0.0.1:3306 (db: sangupkc_account, user: root, no password)"
    echo "App: http://127.0.0.1:8000"
    # 4 workers: a Flight Finder search runs inside its own request while the page polls its progress
    exec env PHP_CLI_SERVER_WORKERS=4 "$PHP" -S 127.0.0.1:8000 -t public index.php ;;
  stop)
    "$T/mysql/bin/mysqladmin" --defaults-file="$T/my.cnf" shutdown && echo "MySQL stopped" ;;
  status)
    "$T/mysql/bin/mysqladmin" --defaults-file="$T/my.cnf" ping ;;
  mysql)
    shift; exec "$T/mysql/bin/mysql" --defaults-file="$T/my.cnf" sangupkc_account "$@" ;;
  artisan)
    shift; exec "$PHP" artisan "$@" ;;
  composer)
    shift; exec "$PHP" -d memory_limit=-1 "$T/bin/composer.phar" "$@" ;;
  *) echo "Usage: ./dev.sh start|stop|status|mysql|artisan|composer" ;;
esac
