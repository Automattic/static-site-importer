# shellcheck shell=bash
# Sourced by the ops scripts: load the operator's env file ($LOOP_ENV, default
# ~/.config/import-loop/env) when it exists. The file supplies defaults: a
# variable already set in the environment keeps its value.
loop_env_file=${LOOP_ENV:-$HOME/.config/import-loop/env}
if [ -f "$loop_env_file" ]; then
  loop_env_saved=$(export -p)
  set -a
  # shellcheck disable=SC1090 # operator configuration, not part of the repository.
  . "$loop_env_file"
  set +a
  eval "$loop_env_saved"
  unset loop_env_saved
fi
unset loop_env_file
