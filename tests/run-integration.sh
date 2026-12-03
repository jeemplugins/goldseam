#!/bin/sh
# Runs the integration suite against the local test site.
cd "$(dirname "$0")/.." && GOLDSEAM_WP_LOAD=/home/claude/wptest/wp/wp-load.php php /home/claude/tools/phpunit/vendor/bin/phpunit --testsuite integration "$@"
