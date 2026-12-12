#!/bin/bash
# Run inside vopono by launch.sh. Extra arguments (ex: --resume --exit-on-block) are given to the export.
# Exit codes: 2 = MyCanal check failed, 3 = a provider blocked us during the export (resumable), others = failure
set -e
php ./check_mycanal.php
php manager.php export "$@"
