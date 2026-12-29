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
"""Starts Orca with a log that is written line by line.

Orca opens its log with Python's ordinary buffer: what it said last stays there until some kilobytes have come together, and
whoever reads along hears every control one key too late.

    start.py /usr/bin/orca LOG
"""

import builtins
import runpy
import sys

PROGRAM, LOG = sys.argv[1:3]
ordinary = builtins.open


def by_line(file, mode='r', buffering=-1, *args, **kwargs):
    """The log with a buffer of one line, everything else as asked."""
    return ordinary(file, mode, 1 if file == LOG and mode == 'w' else buffering, *args, **kwargs)


builtins.open = by_line
sys.argv = [PROGRAM, '--debug-file=' + LOG]
runpy.run_path(PROGRAM, run_name='__main__')
