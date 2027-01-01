#!/bin/bash
# This file is part of Moodle - https://moodle.org/
#
# Moodle is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Moodle is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
#
# Runs a command with Orca, the screen reader of Linux desktops, listening on a display of its own (#208). For the
# development environment: nothing on the machine is changed, everything it needs lives in one folder and ends with it.
#
#   MOODLE_URL=… MOODLE_ADMIN_PASSWORD=… tests/screenreader/orca/listen.sh node tests/screenreader/orca/paths.js
#
# Needs: orca, at-spi2-core, dbus, xvfb, openbox, xdotool; a Chromium (PW_CHROMIUM_PATH) and tests/playwright installed.
# Orca speaks into its log (ORCA_LOG for the command): without a speech server it says there word for word what it would
# have said aloud. With one and no sound card it waits for the voice for ever.
set -u

if [ "${1:-}" != "--inside" ]; then
    HERE=$(mktemp -d)
    export HERE HOME="$HERE/home" XDG_RUNTIME_DIR="$HERE/run" DISPLAY="${ORCA_DISPLAY:-:77}" LANG=C.UTF-8
    export ACCESSIBILITY_ENABLED=1 SPEECHD_ADDRESS="unix_socket:$HERE/none.sock" ORCA_LOG="$HERE/orca.log"
    export PLAYWRIGHT_BROWSERS_PATH="${PLAYWRIGHT_BROWSERS_PATH:-/opt/pw-browsers}"
    mkdir -m 700 "$HOME" "$XDG_RUNTIME_DIR"
    Xvfb "$DISPLAY" -screen 0 1280x900x24 > /dev/null 2>&1 &
    X=$!
    sleep 1
    timeout "${ORCA_TIME:-900}" dbus-run-session -- "$0" --inside "$@" 2> >(grep -v dbus-daemon >&2)
    RESULT=$?
    kill "$X"
    rm -rf "$HERE"
    exit $RESULT
fi

shift
openbox > /dev/null 2>&1 &
W=$!
/usr/libexec/at-spi-bus-launcher --launch-immediately > /dev/null 2>&1 &
A=$!
sleep 1
gsettings set org.gnome.desktop.interface toolkit-accessibility true
# Orca is written for the system's own Python, whatever comes first in the path.
"${ORCA_PYTHON:-/usr/bin/python3}" "$(dirname "$0")/start.py" "$(command -v orca)" "$ORCA_LOG" > "$HERE/orca.txt" 2>&1 &
O=$!
for _ in $(seq 20); do
    grep -q "Screen reader on" "$ORCA_LOG" 2> /dev/null && break
    sleep 0.5
done
if ! grep -q "Screen reader on" "$ORCA_LOG" 2> /dev/null; then
    echo "Orca did not start:" >&2
    cat "$HERE/orca.txt" >&2
    kill "$O" "$A" "$W" 2> /dev/null
    exit 2
fi
"$@"
RESULT=$?
# Gone in the middle: what was not heard would be taken for silence.
if ! kill -0 "$O" 2> /dev/null; then
    echo "Orca ended before the command did." >&2
    RESULT=2
fi
kill "$O" "$A" "$W" 2> /dev/null
exit $RESULT
