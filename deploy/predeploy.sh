#!/bin/bash

# Change the timezone to Eastern
sudo timedatectl set-timezone America/New_York

# Update the OS
sudo apt-get update
sudo apt-get -y upgrade

# Install PHP 8.4, the version the website's server, CI and local Docker run. Ubuntu 24.04's own
# packages are 8.3, so it's from packages.sury.org, by version, never the unversioned php-*
# packages, which would get 8.3 (or whatever the repository makes its newest). With 8.3, Composer's
# platform check stops every task, since the dependencies are locked to versions that need 8.4.
# The repository is added as its README (https://packages.sury.org/php/README.txt) says. It
# replaces ppa:ondrej/php, which is frozen and no longer updated.
if [ ! -f /etc/apt/sources.list.d/php.list ]; then
    sudo apt-get -y install lsb-release ca-certificates curl
    curl -sSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
    sudo dpkg -i /tmp/debsuryorg-archive-keyring.deb
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" \
        | sudo tee /etc/apt/sources.list.d/php.list > /dev/null
fi
if ls /etc/apt/sources.list.d/ondrej-ubuntu-php-* > /dev/null 2>&1; then
    sudo add-apt-repository --remove -y ppa:ondrej/php
fi
sudo apt-get update
sudo apt-get install -y php8.4-cli php8.4-curl php8.4-gd php8.4-mysql php8.4-mbstring php8.4-xml \
    php8.4-zip php8.4-memcached
sudo update-alternatives --set php /usr/bin/php8.4

# Get the MariaDB client from MariaDB's repository, in the same major version as production's
# database (11.4), rather than Ubuntu's 10.11. Use its mariadb-* commands (mariadb-dump): the old
# mysql* names (mysqldump) still work, but warn that they're deprecated and will be removed.
if [ ! -f /etc/apt/sources.list.d/mariadb.list ]; then
    sudo curl -sSLo /usr/share/keyrings/mariadb-keyring.gpg https://supplychain.mariadb.com/mariadb-keyring-2019.gpg
    echo "deb [signed-by=/usr/share/keyrings/mariadb-keyring.gpg] https://dlm.mariadb.com/repo/mariadb-server/11.4/repo/ubuntu $(lsb_release -sc) main" \
        | sudo tee /etc/apt/sources.list.d/mariadb.list > /dev/null
    sudo apt-get update
fi

# Install necessary packages. Every one of them must exist in Ubuntu 24.04's repositories: if any
# doesn't, apt installs none of them. (Until December 2026, this list included awscli, which 24.04
# doesn't have, so this line installed nothing.)
sudo apt-get install -y zip unzip poppler-utils mariadb-client

# Install AWS CLI v2, which Ubuntu 24.04 doesn't package, from AWS, or update it if it's installed.
# It goes in /usr/local/bin/aws, where the crontab finds it.
aws_tmp="$(mktemp -d)"
if curl -sSLo "${aws_tmp}/awscliv2.zip" "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" \
    && unzip -q "${aws_tmp}/awscliv2.zip" -d "${aws_tmp}"; then
    sudo "${aws_tmp}/aws/install" --update
else
    echo "Couldn't download AWS CLI v2; leaving whatever is installed." >&2
fi
rm -rf "${aws_tmp}"
