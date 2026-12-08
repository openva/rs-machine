# The same major version as production's database (MariaDB 11.4, on RDS). Its image has only the
# mariadb-* commands (mariadb-admin, mariadb-dump), not the old mysql* names.
FROM mariadb:11.4

# "When a container is started for the first time, a new database with the specified name
# will be created and initialized with the provided configuration variables. Furthermore,
# it will execute files with extensions .sh, .sql and .sql.gz that are found in
# /docker-entrypoint-initdb.d. Files will be executed in alphabetical order."
#       -- from https://hub.docker.com/_/mariadb/#initializing-a-fresh-instance
COPY database.sql /docker-entrypoint-initdb.d/

ENV MARIADB_DATABASE=richmondsunlight
ENV MARIADB_USER=ricsun
ENV MARIADB_PASSWORD=password
ENV MARIADB_ROOT_PASSWORD=password

EXPOSE 3306
