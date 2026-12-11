set -e
php ./check_mycanal.php
php -d log_errors=1 -d error_log=./php_errors.log manager.php export
