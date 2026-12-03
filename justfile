# Fork-only: build our OpnForm images locally and ship them to the server, instead of pulling
# upstream's jhumanj/opnform-* images (which lack our patches, e.g. Imagick for email images).
# The client is built from the same checkout as the API so the two versions always match.

deploy_host := "intern.reningsborg.se"
compose_dir := "/srv/docker/compose"
# Every compose service on the server that runs one of our images. The worker and scheduler share
# the API image; notification emails are sent from the queue worker, so it must be restarted too.
services := "opnform-api opnform-worker opnform-scheduler opnform-client"
version := `git describe --tags --always --dirty`
upstream_url := "https://github.com/JhumanJ/OpnForm.git"

# Tracks upstream releases rather than upstream main, since main carries unreleased work. Merges
# rather than rebases, so the fork never needs a force-push and each sync resolves conflicts once.
# Merge the newest upstream release tag into the current branch (does not push)
sync-upstream:
    #!/usr/bin/env bash
    set -euo pipefail
    git remote get-url upstream >/dev/null 2>&1 || git remote add upstream {{upstream_url}}
    if ! git diff --quiet HEAD; then
        echo "Commit or stash your changes before syncing." >&2
        exit 1
    fi
    git fetch upstream --tags
    release=$(git tag --list 'v*' --sort=-v:refname | head -n1)
    echo "Merging upstream release $release"
    git merge --no-ff -m "Merge upstream release $release" "$release"
    echo "Fork changes on top of $release:"
    git diff --stat "$release" HEAD

build-container:
    DOCKER_BUILDKIT=1 docker build \
        --network=host \
        --file docker/Dockerfile.api \
        --build-arg APP_VERSION={{version}} \
        --tag opnform-api \
        .
    DOCKER_BUILDKIT=1 docker build \
        --network=host \
        --file docker/Dockerfile.client \
        --tag opnform-client \
        .

deploy-container:
    docker save opnform-api:latest opnform-client:latest | bzip2 | pv | ssh {{deploy_host}} 'bunzip2 | docker load'
    ssh {{deploy_host}} 'cd {{compose_dir}} && docker compose up -d {{services}}'
