#!/usr/bin/env bash
################################################################################
#
# Bash Laravel Pint
#
# This script fails if Pint has to fix anything or if Pint fails to fix something
#
# Exit 0 if no errors found
# Exit 1 if errors were found and fixed
# Exit 3 if errors were found and could not be fixed
#
# Requires
# - php
#
# Arguments
# See: https://laravel.com/docs/9.x/pint
#
################################################################################

RED='\033[0;31m'
BACKGROUND_RED='\033[0;41m'
YELLOW='\033[0;33m'
BOLD_YELLOW='\033[1;33m'
NC='\033[0m' # No Color

# Check for Pint
if [ ! -f "./vendor/bin/pint" ]; then
  echo -e "${RED}Please install Pint (composer require laravel/pint --dev)${NC}"
  exit 1
fi

# The runner hands Pint a private snapshot of the staged files, so whatever
# Pint rewrites here never reaches the checkout. Note each file's contents
# first, so the files Pint changed can be named in the command to run.
declare -a before=()
for file in "$@"; do
    before+=("$(cksum < "$file" 2>/dev/null)")
done

# Preserve each filename as one argument. Evaluating a joined command lets
# whitespace or shell metacharacters in staged filenames change what runs.
command_result=$(./vendor/bin/pint "$@")
command_status=$?

declare -a reformatted=()
index=0
for file in "$@"; do
    if [ "$(cksum < "$file" 2>/dev/null)" != "${before[$index]}" ]; then
        reformatted+=("$file")
    fi
    index=$((index + 1))
done

if [[ "$command_result" == *"FAIL"* ]]; then
    echo "$command_result"
    echo -e "${BACKGROUND_RED} Pint failed ${RED} Pint was unable to fix some issues in your files. \
Please fix the errors and try again.${NC}"
    exit 3
fi

if [ "${#reformatted[@]}" -gt 0 ] || [[ "$command_result" == *"FIXED"* ]]; then
    # Like the Rector hook: name the fix and leave the checkout to the author.
    if [ "${#reformatted[@]}" -eq 0 ]; then
        reformatted=("$@")
    fi
    quoted=$(printf ' %q' "${reformatted[@]}")
    echo -e "${BOLD_YELLOW} Pint would reformat staged files.${YELLOW} Nothing in your checkout was changed. Run this in your checkout, review the result and commit again:${NC}"
    echo "  vendor/bin/pint${quoted} && git add${quoted}"
    exit 1
fi

if [ "$command_status" -ne 0 ]; then
    echo "$command_result"
    echo -e "${RED} Pint failed with exit code ${command_status}.${NC}"
    exit "$command_status"
fi

exit 0
