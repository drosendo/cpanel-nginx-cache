#!/usr/bin/env bash
#
# Build the installable zip and publish it as a GitHub release.
#
#   bin/build-release.sh                 # build dist/ only
#   bin/build-release.sh --publish       # build, tag and publish
#
# The zip is produced with `git archive`, so .gitattributes export-ignore rules
# decide what ships, and the archive unpacks to cpanel-nginx-cache/ — the folder
# name WordPress requires. The updater looks for exactly this asset name:
#   cpanel-nginx-cache-<version>.zip
set -euo pipefail

cd "$(dirname "$0")/.."

SLUG="cpanel-nginx-cache"
VERSION="$(grep -m1 '^ \* Version:' "$SLUG.php" | sed 's/.*Version:[[:space:]]*//' | tr -d '\r')"
TAG="v${VERSION}"

if [[ -z "$VERSION" ]]; then
	echo "Could not read Version from $SLUG.php" >&2
	exit 1
fi

if [[ -n "$(git status --porcelain)" ]]; then
	echo "Working tree is dirty. Commit before building a release." >&2
	exit 1
fi

mkdir -p dist
rm -f "dist/${SLUG}-${VERSION}.zip"

git archive --format=zip --prefix="${SLUG}/" -o "dist/${SLUG}-${VERSION}.zip" HEAD

echo "Built dist/${SLUG}-${VERSION}.zip"
unzip -l "dist/${SLUG}-${VERSION}.zip" | tail -1

if [[ "${1:-}" == "--publish" ]]; then
	if git rev-parse "$TAG" >/dev/null 2>&1; then
		echo "Tag $TAG already exists." >&2
		exit 1
	fi

	git tag -a "$TAG" -m "$TAG"
	git push origin "$TAG"

	gh release create "$TAG" "dist/${SLUG}-${VERSION}.zip" \
		--title "${VERSION}" \
		--generate-notes

	echo "Published $TAG"
fi
