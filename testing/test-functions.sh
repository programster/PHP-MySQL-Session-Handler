#!/bin/bash

# The functions shared by run-all-php-versions.sh and run-all-database-versions.sh, which source it, to build the PHP
# images, start a database server in Docker, and run the tests against it.
#
# Each script starts one database container at a time, on an internal Docker network of its own, which connects only
# the PHP containers to it, with no way out to anywhere else. The database's password is made up for each run, and is
# given to the containers in files only this user can read (--env-file), never on a command line, where any user could
# see it in the process list.
#
# Before sourcing it, set TESTING_DIR (this folder), REPO_DIR (the repository) and NAME_PREFIX (which keeps the two
# scripts' containers and networks apart, so they can run at once).


# The name of the image for a version of PHP.
imageName() {
    echo "mysql-session-handler-php${1}-test"
}


# Build the image for a version of PHP, unless it already exists (or REBUILD is 1). Returns non-zero if it can't.
buildPhpImage() {
    local PHP_VERSION="$1"
    local IMAGE
    IMAGE="$(imageName "${PHP_VERSION}")"

    if [ "${REBUILD}" -eq 1 ] || ! docker image inspect "${IMAGE}" > /dev/null 2>&1
    then
        echo "building ${IMAGE}..."

        if ! docker build --quiet --pull --build-arg PHP_VERSION="${PHP_VERSION}" --tag "${IMAGE}" \
            "${TESTING_DIR}/php-versions" > /dev/null
        then
            echo "FAILED to build the image for PHP ${PHP_VERSION}"
            return 1
        fi
    fi
}


# Lint every PHP file with a version of PHP, with no network at all. Returns non-zero if any fail.
lintPhp() {
    docker run --rm --network none --volume "${REPO_DIR}:/src:ro" "$(imageName "$1")" \
        sh /src/testing/php-versions/run-in-container.sh lint
}


# Make up a password for this run's database, and write the files the containers are given it in: database.env for the
# database container, and php.env, with the TEST_DB_ settings, for the PHP containers. Sets SECRETS_DIR.
createCredentials() {
    local PASSWORD
    SECRETS_DIR="$(mktemp --directory)"
    chmod 700 "${SECRETS_DIR}"
    PASSWORD="$(od --address-radix=n --format=x1 --read-bytes=24 /dev/urandom | tr --delete ' \n')"

    # The MariaDB images also read the MYSQL_ settings.
    (
        umask 077
        printf '%s\n' \
            "MYSQL_RANDOM_ROOT_PASSWORD=yes" \
            "MYSQL_DATABASE=session_handler_test" \
            "MYSQL_USER=test" \
            "MYSQL_PASSWORD=${PASSWORD}" > "${SECRETS_DIR}/database.env"

        printf '%s\n' \
            "TEST_DB_HOST=${DB_CONTAINER}" \
            "TEST_DB_PORT=3306" \
            "TEST_DB_NAME=session_handler_test" \
            "TEST_DB_USER=test" \
            "TEST_DB_PASSWORD=${PASSWORD}" > "${SECRETS_DIR}/php.env"
    )
}


# Remove the database container, the network and the credentials, e.g. when the script finishes or is interrupted.
cleanUp() {
    docker rm --force "${DB_CONTAINER}" > /dev/null 2>&1
    docker network rm "${NETWORK_NAME}" > /dev/null 2>&1

    if [ -n "${SECRETS_DIR:-}" ]
    then
        rm --recursive --force "${SECRETS_DIR}"
    fi
}


# Start a database server (e.g. mysql:8.4), and wait for it to accept connections, using the given version of PHP.
# Returns non-zero if it doesn't start within 2 minutes.
startDatabase() {
    local DATABASE_IMAGE="$1"
    local PHP_VERSION="$2"
    docker rm --force "${DB_CONTAINER}" > /dev/null 2>&1

    if ! docker run --detach --rm --name "${DB_CONTAINER}" --network "${NETWORK_NAME}" \
        --env-file "${SECRETS_DIR}/database.env" --tmpfs /var/lib/mysql "${DATABASE_IMAGE}" > /dev/null
    then
        echo "FAILED to start a ${DATABASE_IMAGE} container."
        return 1
    fi

    if ! docker run --rm --network "${NETWORK_NAME}" --volume "${REPO_DIR}:/src:ro" \
        --env-file "${SECRETS_DIR}/php.env" "$(imageName "${PHP_VERSION}")" \
        sh /src/testing/php-versions/run-in-container.sh wait
    then
        echo "FAILED: ${DATABASE_IMAGE} didn't accept connections within 2 minutes."
        docker logs --tail 20 "${DB_CONTAINER}"
        return 1
    fi
}


# Run the tests on a version of PHP, against the database that's running. Returns non-zero if any fail.
runTests() {
    docker run --rm --network "${NETWORK_NAME}" --volume "${REPO_DIR}:/src:ro" \
        --env-file "${SECRETS_DIR}/php.env" "$(imageName "$1")" \
        sh /src/testing/php-versions/run-in-container.sh tests
}


# Run PHPStan once, on the given version of PHP, with no network at all. Returns non-zero if it finds anything.
runPhpStan() {
    local PHPSTAN_COMMAND="php vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --no-progress"
    echo
    echo "################ PHPStan (PHP $1)"

    docker run --rm --network none --volume "${REPO_DIR}:/src:ro" "$(imageName "$1")" \
        sh -c "cp --recursive /src /app && cd /app && ${PHPSTAN_COMMAND} --memory-limit=1G"
}


DB_CONTAINER="${NAME_PREFIX}-database"
NETWORK_NAME="${NAME_PREFIX}-network"
SECRETS_DIR=""
