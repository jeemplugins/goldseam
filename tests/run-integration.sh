#!/bin/sh
# Runs the integration tests against a real WordPress install.
#   GOLDSEAM_WP_LOAD  path to that site's wp-load.php (required)
#   GOLDSEAM_WP_CLI   WP-CLI command, e.g. "php /path/to/wp-cli.phar" (default: wp)
#   PHPUNIT           PHPUnit command (default: phpunit)
: "${GOLDSEAM_WP_LOAD:?Set GOLDSEAM_WP_LOAD to the path of wp-load.php}"
cd "$(dirname "$0")/.." && GOLDSEAM_WP_LOAD="$GOLDSEAM_WP_LOAD" ${PHPUNIT:-phpunit} --testsuite integration "$@"
