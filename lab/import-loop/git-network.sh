#!/usr/bin/env bash
# Sourced by import-loop drivers. Keep the diagnostics and retry budget in sync
# with git-network.mjs. IMPORT_LOOP_GIT_RETRY_DELAY sets the base delay in seconds
# (0 disables the wait in tests).
git_network() (
  local tmp attempt status delay=${IMPORT_LOOP_GIT_RETRY_DELAY:-1}
  local permanent="authentication failed|authorization failed|permission denied|access denied|could not read (username|password)|terminal prompts disabled|repository not found|couldn't find remote ref|not our ref|(returned error: |HTTP(/[0-9.]+)? (code )?)4[0-9][0-9]([^0-9]|$)"
  local transport='unable to access|timed out|connection (timeout|reset|refused|closed|aborted)|failed to connect|could not resolve (host|proxy)|temporary failure in name resolution|(SSL|TLS|gnutls)[ _-](connect|error|handshake|certificate|alert|recv|read|write)|certificate verification failed|(returned error: |HTTP(/[0-9.]+)? (code )?)5[0-9][0-9]([^0-9]|$)'
  [[ $delay =~ ^([0-9]|10)$ ]] || delay=1
  tmp=$(mktemp -d) || return
  trap 'rm -rf "$tmp"' EXIT
  for attempt in 1 2 3; do
    if LC_ALL=C git "$@" > "$tmp/stdout" 2> "$tmp/stderr"; then
      cat "$tmp/stderr" >&2
      cat "$tmp/stdout"
      return
    else
      status=$?
    fi
    if (( attempt == 3 || status >= 126 && status != 128 )) || LC_ALL=C grep -Eiq "$permanent" "$tmp/stderr" || ! LC_ALL=C grep -Eiq "$transport" "$tmp/stderr"; then
      cat "$tmp/stderr" >&2
      return "$status"
    fi
    if (( delay > 0 )); then sleep "$((attempt * delay))"; fi
  done
)
