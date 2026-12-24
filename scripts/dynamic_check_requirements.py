#! /usr/bin/env python3
#  -*- coding: utf-8 -*-
#
# This file is part of LibreNMS

__author__ = "Orsiris de Jong"
__copyright__ = "Copyright (C) 2021 LibreNMS"

# Only the standard library may be used here: this script checks that the
# dependencies are installed, so it cannot need one of them (such as packaging)
# to run. Python 3.7 and older have no importlib.metadata, so they fall back to
# pkg_resources, which setuptools 82 removed but that needs a newer Python.
import operator
import os
import re
import sys

try:
    from importlib.metadata import distributions
except ImportError:
    distributions = None
    import pkg_resources

args = sys.argv

# verbose flag
verbose = "-v" in args

REQUIREMENT = re.compile(r"^([A-Za-z0-9][A-Za-z0-9._-]*)\s*(.*)$")
SPECIFIER = re.compile(r"^(~=|==|!=|<=|>=|<|>)\s*((?:\d+!)?\d+(?:\.\d+)*(?:\.\*)?)$")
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


# PEP 440 versions: 1.0, 1!1.0, 1.0rc1, 1.0.post1, 1.0.dev1, 1.0+local
VERSION = re.compile(
    r"^v?(?:(?P<epoch>\d+)!)?(?P<release>\d+(?:\.\d+)*)"
    r"(?:[-_.]?(?P<pre>a|b|c|rc|alpha|beta|pre|preview)[-_.]?(?P<pre_n>\d*))?"
    r"(?:-(?P<post_n1>\d+)|[-_.]?(?P<post>post|rev|r)[-_.]?(?P<post_n2>\d*))?"
    r"(?:[-_.]?(?P<dev>dev)[-_.]?(?P<dev_n>\d*))?"
    r"(?:\+[a-z0-9]+(?:[-_.][a-z0-9]+)*)?$",
    re.IGNORECASE,
)
PRE_PHASE = {
    "a": 0,
    "alpha": 0,
    "b": 1,
    "beta": 1,
    "c": 2,
    "rc": 2,
    "pre": 2,
    "preview": 2,
}


def parse_version(version):
    match = VERSION.match(version.strip())
    if not match:
        return None
    pre = match.group("pre")
    post = match.group("post_n1") or match.group("post")
    return {
        "epoch": int(match.group("epoch") or 0),
        "release": [int(number) for number in match.group("release").split(".")],
        "pre": (
            (PRE_PHASE[pre.lower()], int(match.group("pre_n") or 0)) if pre else None
        ),
        "post": (
            int(match.group("post_n1") or match.group("post_n2") or 0) if post else None
        ),
        "dev": int(match.group("dev_n") or 0) if match.group("dev") else None,
    }


def sort_key(version, size):
    # PEP 440 order: 1.0.dev1 < 1.0a1 < 1.0 < 1.0.post1; the local label does not count
    release = version["release"] + [0] * (size - len(version["release"]))
    pre = version["pre"]
    if pre is None:
        only_dev = version["post"] is None and version["dev"] is not None
        pre = (-1, 0) if only_dev else (3, 0)
    post = -1 if version["post"] is None else version["post"]
    dev = float("inf") if version["dev"] is None else version["dev"]
    return (version["epoch"], release, pre, post, dev)


def satisfies(installed, op, wanted):
    have = parse_version(installed)
    want = parse_version(wanted[:-2] if wanted.endswith(".*") else wanted)
    if have is None or want is None:
        return False
    size = max(len(have["release"]), len(want["release"]))
    release = have["release"] + [0] * (size - len(have["release"]))
    prefix = want["release"]
    same_epoch = have["epoch"] == want["epoch"]
    if wanted.endswith(".*"):
        # 8.* matches every 8.x release, pre and post releases included
        matches = same_epoch and release[: len(prefix)] == prefix
        return matches == (op == "==")
    have_key = sort_key(have, size)
    want_key = sort_key(want, size)
    same_release = have_key[:2] == want_key[:2]
    if op == "~=":
        compatible = same_epoch and release[: len(prefix) - 1] == prefix[:-1]
        return have_key >= want_key and compatible
    # >1.0 does not match 1.0.post1, and <1.0 does not match 1.0rc1
    if op == ">" and same_release and have["post"] is not None:
        return False
    if (
        op == "<"
        and same_release
        and (have["pre"] is not None or have["dev"] is not None)
    ):
        return False
    return COMPARE[op](have_key, want_key)


def valid_specifier(op, wanted):
    # PEP 440: a .* suffix only goes with == and !=, and ~= needs at least two release numbers
    if wanted.endswith(".*"):
        return op in ("==", "!=")
    return op != "~=" or "." in wanted.split("!")[-1]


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
        if (
            not match
            or None in specifiers
            or not all(valid_specifier(*specifier.groups()) for specifier in specifiers)
        ):
            print('WARNING: Cannot check the requirement "{}"'.format(line))
            sys.exit(3)
        requirements.append(
            (line, match.group(1), [specifier.groups() for specifier in specifiers])
        )
    return requirements


def installed_versions():
    if distributions is None:
        return {
            normalize(distribution.project_name): distribution.version
            for distribution in pkg_resources.working_set
        }

    installed = {}
    for distribution in distributions():
        # a broken install can leave a distribution without metadata
        metadata = distribution.metadata
        name = metadata.get("Name") if metadata else None
        if name:
            # the first one found is the one that Python imports
            installed.setdefault(normalize(name), metadata.get("Version", ""))
    return installed


base_dir = os.path.abspath(os.path.dirname(os.path.dirname(__file__)))
requirements = parse_requirements(os.path.join(base_dir, "requirements.txt"))
if verbose:
    print("Required packages:", [requirement[0] for requirement in requirements])

installed = installed_versions()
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
