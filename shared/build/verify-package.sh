#!/bin/bash
#
# Generic Package Verification Script
# Usage: Run from extension directory
#

set -e

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
BLUE='\033[0;34m'
NC='\033[0m'

# Check if build.env exists
if [ ! -f "build.env" ]; then
    echo -e "${RED}Error: build.env not found${NC}"
    exit 1
fi

source build.env

PACKAGE_NAME="${PACKAGE_NAME:-${EXTENSION_NAME}_${VERSION}.zip}"

if [ ! -f "$PACKAGE_NAME" ]; then
    echo -e "${RED}Error: Package $PACKAGE_NAME not found${NC}"
    exit 1
fi

echo -e "${BLUE}=========================================${NC}"
echo -e "${BLUE}Package Verification${NC}"
echo -e "${BLUE}=========================================${NC}"
echo ""

# List package contents
echo "Package contents:"
unzip -l "$PACKAGE_NAME"

if unzip -l "$PACKAGE_NAME" | awk '{print $4}' | grep -Eq '(^|/)tests($|/)|(^|/)tests-[^/]+($|/)'; then
    echo ""
    echo -e "${RED}Error: Package contains test directories${NC}"
    exit 1
fi

if unzip -l "$PACKAGE_NAME" | awk '{print $4}' | grep -Eq '(^|/)Dockerfile(\.[^/]*)?$|(^|/)(docker-compose|compose)[^/]*\.ya?ml$'; then
    echo ""
    echo -e "${RED}Error: Package contains Docker or Compose files${NC}"
    exit 1
fi

# Check the archive itself, including bundled plugins. Package children pass
# this check in their own build before the package embeds their archives.
LANGUAGE_WORK="$(mktemp -d)"
trap 'rm -rf "$LANGUAGE_WORK"' EXIT
unzip -q "$PACKAGE_NAME" -d "$LANGUAGE_WORK"
while IFS= read -r -d '' directory; do
    if [ "$(basename "$(dirname "$directory")")" = language ]; then
        case "$(basename "$directory")" in
            de-DE|en-GB|fr-FR) ;;
            *) echo -e "${RED}Error: Package contains an unsupported language folder: ${directory#"$LANGUAGE_WORK/"}${NC}"; exit 1 ;;
        esac
    fi
done < <(find "$LANGUAGE_WORK" -type d -print0)

LANGUAGE_COUNT=0
while IFS= read -r -d '' language; do
    tag="$(basename "$(dirname "$language")")"
    case "$tag" in
        de-DE|en-GB|fr-FR) ;;
        *) echo -e "${RED}Error: unsupported language tag $tag${NC}"; exit 1 ;;
    esac
    for required in de-DE en-GB fr-FR; do
        counterpart="$(dirname "$(dirname "$language")")/$required/$(basename "$language")"
        counterpart="${counterpart//$tag./$required.}"
        if [ ! -f "$counterpart" ]; then
            echo -e "${RED}Error: missing $required counterpart: ${counterpart#"$LANGUAGE_WORK/"}${NC}"
            exit 1
        fi
    done
    LANGUAGE_COUNT=$((LANGUAGE_COUNT + 1))
done < <(find "$LANGUAGE_WORK" -type f -path '*/language/*/*.ini' -print0)

if [ "$LANGUAGE_COUNT" -eq 0 ]; then
    echo -e "${RED}Error: Package contains no language files${NC}"
    exit 1
fi

php "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/../tests/lang-lint.php" --package "$LANGUAGE_WORK"

echo "Verified de-DE/en-GB/fr-FR counterparts for $LANGUAGE_COUNT language files"

# Every copy of the shared installer in the archive must be complete: script.php loads it before
# Joomla copies any file, so a missing file stops the installation. The two retired entry points
# are deliberately not shipped (see prepare-installer.php).
SHARED_INSTALLER="$(cd "$(dirname "${BASH_SOURCE[0]}")/../installer" && pwd)"
INSTALLER_COPIES=0
while IFS= read -r -d '' copy; do
    while IFS= read -r -d '' file; do
        relative="${file#"$SHARED_INSTALLER/"}"
        case "$relative" in
            approve.php|export-backup.php) continue ;;
        esac
        if [ ! -f "$copy/$relative" ]; then
            echo -e "${RED}Error: shared installer file missing: ${copy#"$LANGUAGE_WORK/"}/$relative${NC}"
            exit 1
        fi
    done < <(find "$SHARED_INSTALLER" -type f -print0)
    INSTALLER_COPIES=$((INSTALLER_COPIES + 1))
done < <(find "$LANGUAGE_WORK" -type d -name advansinstaller -print0)

# A script.php loads the copy next to it (__DIR__ . '/advansinstaller/load.php') before Joomla
# copies any file. That copy has to be in the archive: a complete copy elsewhere, such as the one
# a component installs into its administrator folder, cannot stand in for it, so the number of
# copies says nothing here. The loop above has already proved every copy complete.
while IFS= read -r -d '' script; do
    if grep -q 'advansinstaller/load.php' "$script" && [ ! -f "$(dirname "$script")/advansinstaller/load.php" ]; then
        echo -e "${RED}Error: ${script#"$LANGUAGE_WORK/"} loads the shared installer, but the package has no copy next to it${NC}"
        exit 1
    fi
done < <(find "$LANGUAGE_WORK" -type f -name script.php -print0)

echo "Verified $INSTALLER_COPIES complete shared installer copies"

echo ""
echo -e "${GREEN}Package verification complete${NC}"
