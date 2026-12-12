#!/bin/bash

# Lints every file and runs the smoke tests (testing/main.php) on every supported version of PHP, each in its own Docker
# container, against one database server (DEFAULT_DATABASE_VERSION in database-versions.sh), then runs PHPStan once.
# This catches code that only works on newer versions of PHP than the minimum this package supports. To test every
# supported version of MySQL and MariaDB, run run-all-database-versions.sh.
#
# Usage:
#   testing/run-all-php-versions.sh                # test every supported version
#   testing/run-all-php-versions.sh 8.3 8.5        # test only these versions
#   testing/run-all-php-versions.sh --rebuild      # rebuild the PHP images first (e.g. for the latest patch release)
#
# Requires Docker, and "composer install" to have been run, as the tests use the vendor/ directory.
# Exits with 0 if every version passed, or 1 if any failed.

set -o nounset

SUPPORTED_VERSIONS="8.2 8.3 8.4 8.5 8.6"

TESTING_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(dirname "${TESTING_DIR}")"
NAME_PREFIX="mysql-session-handler-php-versions"
source "${TESTING_DIR}/database-versions.sh"
source "${TESTING_DIR}/test-functions.sh"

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
    VERSIONS="${SUPPORTED_VERSIONS}"
fi

if [ ! -f "${REPO_DIR}/vendor/autoload.php" ]
then
    echo "vendor/autoload.php is missing. Please run \"composer install\" first."
    exit 1
fi

trap cleanUp EXIT
cleanUp
FAILED_VERSIONS=""
BUILT_VERSIONS=""
DATABASE_STARTED=0
createCredentials
docker network create --internal "${NETWORK_NAME}" > /dev/null

for VERSION in ${VERSIONS}
do
    echo
    echo "################ PHP ${VERSION}, ${DEFAULT_DATABASE_VERSION}"

    if ! buildPhpImage "${VERSION}"
    then
        FAILED_VERSIONS="${FAILED_VERSIONS} ${VERSION}"
        continue
    fi

    BUILT_VERSIONS="${BUILT_VERSIONS} ${VERSION}"

    # The database is started once, with the first version of PHP that's built, to wait for it.
    if [ "${DATABASE_STARTED}" -eq 0 ]
    then
        if startDatabase "${DEFAULT_DATABASE_VERSION}" "${VERSION}"
        then
            DATABASE_STARTED=1
        else
            DATABASE_STARTED=2
        fi
    fi

    lintPhp "${VERSION}" || FAILED_VERSIONS="${FAILED_VERSIONS} ${VERSION}"

    if [ "${DATABASE_STARTED}" -ne 1 ] || ! runTests "${VERSION}"
    then
        FAILED_VERSIONS="${FAILED_VERSIONS} ${VERSION}"
    fi
done

# Static analysis only needs to run once. It runs on the lowest version tested, as that is the most likely to differ.
PHPSTAN_FAILED=0
LOWEST_VERSION="$(echo ${BUILT_VERSIONS} | tr ' ' '\n' | sort --version-sort | head --lines 1)"

if [ -z "${LOWEST_VERSION}" ] || ! runPhpStan "${LOWEST_VERSION}"
then
    PHPSTAN_FAILED=1
fi

FAILED_VERSIONS="$(echo ${FAILED_VERSIONS} | tr ' ' '\n' | sort --unique --version-sort | tr '\n' ' ')"
echo

if [ -z "${FAILED_VERSIONS// /}" ] && [ "${PHPSTAN_FAILED}" -eq 0 ]
then
    echo "All passed: PHP" ${VERSIONS} "on ${DEFAULT_DATABASE_VERSION}, and PHPStan"
    exit 0
else
    [ -z "${FAILED_VERSIONS// /}" ] || echo "FAILED on PHP: ${FAILED_VERSIONS}"
    [ "${PHPSTAN_FAILED}" -eq 0 ] || echo "FAILED PHPStan"
    exit 1
fi
