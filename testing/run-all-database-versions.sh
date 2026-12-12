#!/bin/bash

# Runs the smoke tests (testing/main.php) against every supported version of MySQL and MariaDB (DATABASE_VERSIONS in
# database-versions.sh), each in its own Docker container, on the lowest supported version of PHP. This catches SQL
# that only works on some of them. To test every supported version of PHP, and run lint and PHPStan, run
# run-all-php-versions.sh.
#
# Usage:
#   testing/run-all-database-versions.sh                            # test every supported version
#   testing/run-all-database-versions.sh mysql:9.7 mariadb:11.8     # test only these versions
#   testing/run-all-database-versions.sh --rebuild                  # rebuild the PHP image first
#
# Requires Docker, and "composer install" to have been run, as the tests use the vendor/ directory.
# Exits with 0 if every version passed, or 1 if any failed.

set -o nounset

TESTING_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(dirname "${TESTING_DIR}")"
NAME_PREFIX="mysql-session-handler-database-versions"
source "${TESTING_DIR}/database-versions.sh"
source "${TESTING_DIR}/test-functions.sh"

# The lowest supported version of PHP, from SUPPORTED_VERSIONS in run-all-php-versions.sh, where the list is kept.
SUPPORTED_PHP_VERSIONS="$(sed --quiet 's/^SUPPORTED_VERSIONS="\(.*\)"$/\1/p' "${TESTING_DIR}/run-all-php-versions.sh")"
PHP_VERSION="$(echo ${SUPPORTED_PHP_VERSIONS} | tr ' ' '\n' | sort --version-sort | head --lines 1)"

REBUILD=0
VERSIONS=""

for ARGUMENT in "$@"
do
    if [ "${ARGUMENT}" = "--rebuild" ]
    then
        REBUILD=1
    else
        VERSIONS="${VERSIONS} ${ARGUMENT}"
    fi
done

if [ -z "${VERSIONS}" ]
then
    VERSIONS="${DATABASE_VERSIONS[*]}"
fi

if [ ! -f "${REPO_DIR}/vendor/autoload.php" ]
then
    echo "vendor/autoload.php is missing. Please run \"composer install\" first."
    exit 1
fi

if [ -z "${PHP_VERSION}" ]
then
    echo "Couldn't read SUPPORTED_VERSIONS from run-all-php-versions.sh."
    exit 1
fi

trap cleanUp EXIT
cleanUp

if ! buildPhpImage "${PHP_VERSION}"
then
    exit 1
fi

FAILED_VERSIONS=""
createCredentials
docker network create --internal "${NETWORK_NAME}" > /dev/null

for VERSION in ${VERSIONS}
do
    echo
    echo "################ PHP ${PHP_VERSION}, ${VERSION}"

    if ! startDatabase "${VERSION}" "${PHP_VERSION}" || ! runTests "${PHP_VERSION}"
    then
        FAILED_VERSIONS="${FAILED_VERSIONS} ${VERSION}"
    fi

    docker rm --force "${DB_CONTAINER}" > /dev/null 2>&1
done

echo

if [ -z "${FAILED_VERSIONS}" ]
then
    echo "All passed: PHP ${PHP_VERSION} on" ${VERSIONS}
    exit 0
else
    echo "FAILED on:${FAILED_VERSIONS}"
    exit 1
fi
