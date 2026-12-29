#!/usr/bin/env bash
# For GitHub Actions: the one version of Flutter that this workspace is built with, from Google and checked by its hash.
# A new version: change all three here (https://docs.flutter.dev/install/archive) and `sdk` in the pubspec files.
set -euo pipefail

version=3.50.4
case "$(uname -s)-$(uname -m)" in
    Linux-x86_64)
        file=linux/flutter_linux_$version-stable.tar.xz
        sha256=42e2c5ae1fb14b1653570b17d5f7b30d11cc3fb412d03e695ef8150bb8abf468
        ;;
    Darwin-arm64)
        file=macos/flutter_macos_arm64_$version-stable.zip
        sha256=1a2b7f8d79929ac65234d9e779f88be6f7ef94b1244abd694637c371ed72f8ed
        ;;
    *)
        echo "No Flutter is chosen for this computer." >&2
        exit 1
        ;;
esac

archive=$RUNNER_TEMP/$(basename "$file")
curl -fsSL --retry 3 -o "$archive" "https://storage.googleapis.com/flutter_infra_release/releases/stable/$file"
echo "$sha256  $archive" | shasum -a 256 --check --strict
case $file in
    *.zip) unzip -q "$archive" -d "$RUNNER_TEMP" ;;
    *) tar -xJf "$archive" -C "$RUNNER_TEMP" ;;
esac
rm "$archive"

echo "$RUNNER_TEMP/flutter/bin" >> "$GITHUB_PATH"
"$RUNNER_TEMP/flutter/bin/flutter" config --no-analytics --no-cli-animations >/dev/null
"$RUNNER_TEMP/flutter/bin/flutter" --version
