#!/bin/bash
docker compose -f /Users/nmjuune/Workspace/DockerCompose/DockerLAMP/compose.yaml exec -T php_fpm php "$@"
