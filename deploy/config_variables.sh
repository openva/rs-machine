#!/bin/bash
#==================================================================================
# Uses environment variables within GitHub to populate includes/settings.inc.php
# prior to deployment.
#==================================================================================

# Manticore, the search engine (see richmondsunlight.com's class.SearchServer.php), is on the web server,
# as Memcached is, so it needs no secret of its own.
MANTICORE_SERVER="${MANTICORE_SERVER:-${MEMCACHED_SERVER:-}}"

# Define the list of environmental variables that we need to populate during deployment.
variables=(
	LIS_FTP_USERNAME
	LIS_FTP_PASSWORD
	PDO_DSN
	PDO_SERVER
	PDO_USERNAME
	PDO_PASSWORD
	MYSQL_DATABASE
	GMAPS_KEY
	OPENSTATES_KEY
	OPENVA_KEY
	VA_DECODED_KEY
	LIS_KEY
	MAPBOX_TOKEN
	MEMCACHED_SERVER
	MANTICORE_SERVER
	OPENAI_KEY
	SLACK_WEBHOOK
	API_URL
	IA_ACCESS_KEY
	IA_SECRET_KEY
)

# Iterate over the variables and make sure that they're all populated.
for i in "${variables[@]}"
do
	if [ -z "${!i}" ]; then
		echo "GitHub Actions has no value set for $i -- aborting"
		exit 1
	fi
done

# Variables that are filled in if they're set, and otherwise left empty, rather than aborting: the
# SES SMTP credentials, which only the portfolio_email and daily_email tasks use, and the Bluesky
# app password, which only the day_post and bill_posts tasks use, and only once BLUESKY_POST is on.
optional_variables=(
	AWS_SES_SMTP_USERNAME
	AWS_SES_SMTP_PASSWORD
	BLUESKY_APP_PASSWORD
)
for i in "${optional_variables[@]}"
do
	if [ -z "${!i:-}" ]; then
		echo "GitHub Actions has no value set for $i, so the tasks that need it can't send or post"
	fi
done

# Now iterate over again and perform the replacement.
cp includes/settings-default.inc.php includes/settings.inc.php
for i in "${variables[@]}"
do
	sed -i -e "s|define('$i', '')|define('$i', '${!i}')|g" includes/settings.inc.php
done

# The optional ones, escaped for sed's replacement (an SES password can have characters that
# sed would otherwise read as its own).
for i in "${optional_variables[@]}"
do
	value="$(printf '%s' "${!i:-}" | sed -e 's/[\\|&]/\\&/g')"
	sed -i -e "s|define('$i', '')|define('$i', '$value')|g" includes/settings.inc.php
done
