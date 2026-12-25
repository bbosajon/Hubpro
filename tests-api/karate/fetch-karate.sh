#!/bin/sh
set -e
KARATE_VERSION="${KARATE_VERSION:-1.5.1}"
cd "$(dirname "$0")"
mkdir -p lib
curl -fL -o lib/karate.jar "https://github.com/karatelabs/karate/releases/download/v${KARATE_VERSION}/karate-${KARATE_VERSION}.jar"
echo "Karate ${KARATE_VERSION} saved to tests-api/karate/lib/karate.jar"
