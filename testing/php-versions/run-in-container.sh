#!/bin/sh
# Runs inside a test container (see testing/test-functions.sh). The repository is mounted read-only at /src, so it's
# copied to /app first, so nothing the tests do can change it.
#
# Usage: run-in-container.sh lint     lints every PHP file in src/ and testing/
#        run-in-container.sh tests    runs the tests, against the database in the TEST_DB_ environment variables
#        run-in-container.sh wait     waits up to 2 minutes for that database to accept connections
#
# Exits with 0 if everything passed, or 1 if anything failed.

cp --recursive /src /app
FAILED=0

if [ "$1" = "lint" ]
then
    echo "=== lint (PHP $(php -r 'echo PHP_VERSION;'))"

    # Fail if there's nothing to lint (e.g. find is missing), rather than quietly linting nothing.
    FILES=$(find /app/src /app/testing -name "*.php")
    NUM_LINT_FAILURES=0

    if [ -z "$FILES" ]
    then
        echo "  FAIL lint: found no PHP files to lint (is find installed?)"
        NUM_LINT_FAILURES=1
    fi

    for FILE in $FILES
    do
        if ! OUTPUT=$(php --syntax-check "$FILE" 2>&1)
        then
            echo "$OUTPUT"
            NUM_LINT_FAILURES=$((NUM_LINT_FAILURES + 1))
        fi
    done

    echo "lint failures: ${NUM_LINT_FAILURES}"
    [ "$NUM_LINT_FAILURES" -eq 0 ] || FAILED=1
elif [ "$1" = "tests" ]
then
    php -d zend.assertions=1 -d assert.exception=1 /app/testing/main.php || FAILED=1
elif [ "$1" = "wait" ]
then
    php /app/testing/wait-for-database.php || FAILED=1
else
    echo "Usage: run-in-container.sh lint|tests|wait"
    FAILED=1
fi

exit $FAILED
