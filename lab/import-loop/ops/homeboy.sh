# shellcheck shell=bash
# Keep successful stdout available to callers; report refusals before piping it to jq.
checked_homeboy() {
  local out status reason
  out=$(homeboy "$@") || {
    status=$?
    reason=$(jq -er '.summary | strings | select(length > 0)' <<<"$out" 2>/dev/null) || reason=$out
    printf '%s: %s\n' "${0##*/}" "$reason" >&2
    return "$status"
  }
  printf '%s\n' "$out"
}
