#!/bin/bash

# The database servers the package is tested against, as Docker images: every supported release of MySQL (its LTS
# releases and the current innovation release, see https://endoflife.date/mysql) and every supported LTS release of
# MariaDB (see https://endoflife.date/mariadb). It's sourced by run-all-php-versions.sh and
# run-all-database-versions.sh, so the list is only kept here.
DATABASE_VERSIONS=(mysql:8.4 mysql:9.7 mysql:26.10 mariadb:10.11 mariadb:11.4 mariadb:11.8 mariadb:12.3)

# The one that run-all-php-versions.sh tests every version of PHP against: the oldest supported MySQL LTS.
DEFAULT_DATABASE_VERSION="mysql:8.4"
