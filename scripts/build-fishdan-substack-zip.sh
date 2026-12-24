#!/bin/sh
# Build the WordPress install zip for plugins/fishdan-substack.
# The archive contains a single top-level folder named fishdan-substack.
# Usage: scripts/build-fishdan-substack-zip.sh [output-zip]
set -eu

ROOT=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
PLUGIN_DIR="$ROOT/plugins/fishdan-substack"
ENTRY="$PLUGIN_DIR/fishdan-substack.php"
README="$PLUGIN_DIR/readme.txt"
OUT=${1:-"$ROOT/fishdan-substack.zip"}
ASSET_NAME=fishdan-substack.zip

if [ ! -f "$ENTRY" ]; then
	echo "error: plugin entry file not found: $ENTRY" >&2
	exit 1
fi

header_version=$(grep -E '^[[:space:]]*\*[[:space:]]*Version:' "$ENTRY" | head -1 | sed -E 's/.*Version:[[:space:]]*//')
constant_version=$(grep -E "define\( 'DFISH_SUBSTACK_VERSION'" "$ENTRY" | head -1 | sed -E "s/.*'([^']+)'.*/\1/")
stable_tag=$(grep -E '^Stable tag:' "$README" | head -1 | sed -E 's/^Stable tag:[[:space:]]*//')

if [ -z "$header_version" ] || [ -z "$constant_version" ] || [ -z "$stable_tag" ]; then
	echo "error: could not read plugin version from header, constant, or readme.txt" >&2
	exit 1
fi

if [ "$header_version" != "$constant_version" ] || [ "$header_version" != "$stable_tag" ]; then
	echo "error: plugin versions do not match (header=$header_version constant=$constant_version stable_tag=$stable_tag)" >&2
	exit 1
fi

if [ -n "${FISHDAN_RELEASE_TAG:-}${GITHUB_REF_NAME:-}" ]; then
	tag=${FISHDAN_RELEASE_TAG:-$GITHUB_REF_NAME}
	case $tag in
	v[0-9]*.[0-9]*.[0-9]*)
		tag_version=${tag#v}
		if [ "$tag_version" != "$header_version" ]; then
			echo "error: plugin Version $header_version does not match tag $tag" >&2
			exit 1
		fi
		;;
	*)
		if [ -n "${FISHDAN_RELEASE_TAG:-}" ] || [ "${GITHUB_REF_TYPE:-}" = "tag" ]; then
			echo "error: tag $tag is not vMAJOR.MINOR.PATCH" >&2
			exit 1
		fi
		;;
	esac
fi

tmpdir=$(mktemp -d)
trap 'rm -rf "$tmpdir"' EXIT

mkdir -p "$tmpdir/fishdan-substack"
# Copy the plugin tree, then drop local junk. Keep tests and the vendored checker.
tar -C "$PLUGIN_DIR" -cf - . | tar -C "$tmpdir/fishdan-substack" -xf -
rm -rf "$tmpdir/fishdan-substack/.git" "$tmpdir/fishdan-substack/.github"

# Recreate a stable zip name even if the caller passed another path.
case $OUT in
/*) ;;
*) OUT="$(pwd)/$OUT" ;;
esac
out_dir=$(dirname -- "$OUT")
mkdir -p "$out_dir"
rm -f "$OUT"
( cd "$tmpdir" && zip -rq "$OUT" fishdan-substack )

# Confirm WordPress will see wp-content/plugins/fishdan-substack.
if ! unzip -l "$OUT" | grep -q 'fishdan-substack/fishdan-substack.php'; then
	echo "error: zip is missing fishdan-substack/fishdan-substack.php" >&2
	exit 1
fi
if unzip -l "$OUT" | grep -E '^[[:space:]]*[0-9]+[[:space:]].*[[:space:]]plugins/' >/dev/null; then
	echo "error: zip contains a plugins/ prefix; WordPress would not install the plugin folder" >&2
	exit 1
fi

echo "built $OUT (version $header_version, asset $ASSET_NAME)"
