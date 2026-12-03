#! /usr/bin/env python3
#  -*- coding: utf-8 -*-
#
# This file is part of LibreNMS

__author__ = "Orsiris de Jong"
__copyright__ = "Copyright (C) 2021 LibreNMS"

# Only the standard library may be used here: this script checks that the
# dependencies are installed, so it cannot need one of them (such as packaging)
# to run. pkg_resources is no option either: setuptools 82 removed it.
import operator
import os
import re
import sys
from importlib.metadata import distributions

args = sys.argv

# verbose flag
verbose = "-v" in args

REQUIREMENT = re.compile(r"^([A-Za-z0-9][A-Za-z0-9._-]*)\s*(.*)$")
SPECIFIER = re.compile(r"^(~=|==|!=|<=|>=|<|>)\s*(\d+(?:\.\d+)*(?:\.\*)?)$")
COMPARE = {
    "==": operator.eq,
    "!=": operator.ne,
    "<=": operator.le,
    ">=": operator.ge,
    "<": operator.lt,
    ">": operator.gt,
}


def normalize(name):
    # PEP 503: PyMySQL and pymysql, or command_runner and command-runner, are the same project
    return re.sub(r"[-_.]+", "-", name).lower()


def release(version):
    # Only the release numbers are compared (5.9.6 of 5.9.6.post1), which is
    # enough for the version limits of requirements.txt
    match = re.match(r"\d+(?:\.\d+)*", version)
    return [int(number) for number in match.group().split(".")] if match else []


def satisfies(installed, op, wanted):
    have = release(installed)
    want = release(wanted)
    size = max(len(have), len(want))
    have += [0] * (size - len(have))
    padded = want + [0] * (size - len(want))
    if wanted.endswith(".*") and op in ("==", "!="):
        # 8.* matches every 8.x release
        return (have[: len(want)] == want) == (op == "==")
    if op == "~=":
        return have >= padded and have[: len(want) - 1] == want[:-1]
    return COMPARE[op](have, padded)


def parse_requirements(filename):
    try:
        with open(filename, "r", encoding="utf-8") as file_handle:
            lines = file_handle.read().splitlines()
    except OSError:
        print(
            'WARNING: No requirements.txt file found as "{}". Please check path or create an empty one'.format(
                filename
            )
        )
        sys.exit(3)

    requirements = []
    for line in lines:
        line = line.split("#", 1)[0].strip()
        if not line:
            continue
        match = REQUIREMENT.match(line)
        specifiers = []
        if match:
            specifiers = [
                SPECIFIER.match(specifier.strip())
                for specifier in match.group(2).split(",")
                if specifier.strip()
            ]
        if not match or None in specifiers:
            print('WARNING: Cannot check the requirement "{}"'.format(line))
            sys.exit(3)
        requirements.append(
            (line, match.group(1), [specifier.groups() for specifier in specifiers])
        )
    return requirements


base_dir = os.path.abspath(os.path.dirname(os.path.dirname(__file__)))
requirements = parse_requirements(os.path.join(base_dir, "requirements.txt"))
if verbose:
    print("Required packages:", [requirement[0] for requirement in requirements])

installed = {}
for distribution in distributions():
    # a broken install can leave a distribution without metadata
    metadata = distribution.metadata
    name = metadata.get("Name") if metadata else None
    if name:
        # the first one found is the one that Python imports
        installed.setdefault(normalize(name), metadata.get("Version", ""))

missing = []
conflicts = []
for requirement, name, specifiers in requirements:
    version = installed.get(normalize(name))
    if version is None:
        missing.append(requirement)
    elif not all(satisfies(version, op, wanted) for op, wanted in specifiers):
        conflicts.append(
            "{} {} is installed, {} is required".format(name, version, requirement)
        )

if verbose:
    for requirement in missing:
        print("Package not found: {}".format(requirement))
    for conflict in conflicts:
        print("Required version not satisfied: {}".format(conflict))

if missing:
    sys.exit(1)
if conflicts:
    sys.exit(2)
sys.exit(0)
