#!/bin/bash

cd /home/ubuntu/rs-machine/ || exit

# Set up the crontab, which also ends the pause that predeploy.sh began
crontab deploy/crontab.txt
rm -f "${HOME}/.rs-machine-deploy-paused"

# Log a record of this deployment
echo -e "$(date)\tSuccessful deployment \r" >> deploy.log
