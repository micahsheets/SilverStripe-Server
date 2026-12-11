#!/usr/bin/env zsh
set -e

zmodload zsh/zutil
zparseopts -D -E v:=opt_version -version:=opt_version s:=opt_script -script:=opt_script

BASE_VERSION="${opt_version[2]:-1.0}"
JULIAN_SUFFIX=$(date +%y%j-%H%M%S)
VERSION="${BASE_VERSION}-${JULIAN_SUFFIX}"

IGNORE_DIRS=("public" "vendor" "silverstripe-cache" ".git" ".github" ".ddev" ".vscode" "node_modules" "patches" "dist" "scripts" "_reference")

AVAILABLE_TARGETS=()
if [[ -d "app" ]]; then
  AVAILABLE_TARGETS+=("app")
fi

for d in *(/); do
  if [[ "$d" == "app" ]]; then
    continue
  fi
  if (( ! ${IGNORE_DIRS[(Ie)$d]} )) && [[ -f "$d/_config.php" ]]; then
    AVAILABLE_TARGETS+=("$d")
  fi
done

if (( $# > 0 )); then
  if [[ "$1" == "all" ]]; then
    SELECTED_TARGETS=("${AVAILABLE_TARGETS[@]}")
  elif [[ "$1" == "none" ]]; then
    SELECTED_TARGETS=()
  else
    SELECTED_TARGETS=("$@")
  fi
else
  echo "Building patch version: $VERSION"
  if (( ${#AVAILABLE_TARGETS} > 0 )); then
    echo "Available targets (app and modules):"
    for i in {1..${#AVAILABLE_TARGETS}}; do
      echo "  [$i] ${AVAILABLE_TARGETS[$i]}"
    done
    echo ""
    read "CHOICES?Enter target numbers separated by spaces (or 'all' / 'none'): "
  else
    CHOICES="none"
  fi

  SELECTED_TARGETS=()
  if [[ "$CHOICES" == "all" ]]; then
    SELECTED_TARGETS=("${AVAILABLE_TARGETS[@]}")
  elif [[ "$CHOICES" != "none" && -n "$CHOICES" ]]; then
    for idx in ${=CHOICES}; do
      if [[ -n "${AVAILABLE_TARGETS[$idx]}" ]]; then
        SELECTED_TARGETS+=("${AVAILABLE_TARGETS[$idx]}")
      fi
    done
  fi
fi

for target in "${SELECTED_TARGETS[@]}"; do
  if [[ ! -d "$target" ]]; then
    echo "Error: Target folder '$target' does not exist in $PWD"
    exit 1
  fi
done

mkdir -p patches
STAGE_DIR=$(mktemp -d "${TMPDIR:-/tmp}/patch-stage.XXXXXX")
trap 'rm -rf "$STAGE_DIR"' EXIT

for target in "${SELECTED_TARGETS[@]}"; do
  ditto -X --noextattr --noqtn "$target" "$STAGE_DIR/$target"
done

rm -f "$STAGE_DIR/app/patch-manifest.json"

CREATED_AT=$(date -u +"%Y-%m-%dT%H:%M:%SZ")
SCRIPT_VAL="${opt_script[2]:-}"

{
  printf '{\n'
  printf '  "target": "av-touchpanel",\n'
  printf '  "version": "%s",\n' "$VERSION"
  printf '  "base_version": "%s",\n' "$BASE_VERSION"
  printf '  "created_at": "%s",\n' "$CREATED_AT"
  if [[ -n "$SCRIPT_VAL" ]]; then
    printf '  "script": "%s",\n' "$SCRIPT_VAL"
  fi
  printf '  "modules": ['
  first=1
  for target in "${SELECTED_TARGETS[@]}"; do
    if (( first )); then
      first=0
    else
      printf ', '
    fi
    printf '"%s"' "$target"
  done
  printf '],\n'
  printf '  "files": ['
  first=1
  if (( ${#SELECTED_TARGETS} > 0 )); then
    while IFS= read -r rel_file; do
      if (( first )); then
        first=0
      else
        printf ', '
      fi
      printf '"%s"' "$rel_file"
    done < <(cd "$STAGE_DIR" && find "${SELECTED_TARGETS[@]}" -type f ! -name '.DS_Store' | sort)
  fi
  printf ']\n'
  printf '}\n'
} > "$STAGE_DIR/manifest.json"

ZIP_PATH="$PWD/patches/patch-${VERSION}.zip"
rm -f "$ZIP_PATH"
(
  cd "$STAGE_DIR"
  zip -rq "$ZIP_PATH" manifest.json "${SELECTED_TARGETS[@]}" -x "*.DS_Store" -x "__MACOSX/*"
)

echo "Created $ZIP_PATH"
unzip -p "$ZIP_PATH" manifest.json
