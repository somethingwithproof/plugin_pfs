#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
"""Keep the checkout command available alongside the packaged validator."""

from pathlib import Path
from runpy import run_path


if __name__ == "__main__":
    run_path(str(Path(__file__).resolve().parents[1] / "locales" / "check_translations.py"), run_name="__main__")
