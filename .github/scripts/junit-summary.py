"""Writes the totals of a PHPUnit JUnit report to the GitHub job summary.

Usage: junit-summary.py <title> <junit.xml>

Fails (exit 1) if the report is missing or no test ran, so a PHPUnit run that
ends without executing anything cannot pass unnoticed.
"""

import os
import sys
import xml.etree.ElementTree as ET


def main() -> int:
    title, path = sys.argv[1], sys.argv[2]
    summary = os.environ.get("GITHUB_STEP_SUMMARY")

    if not os.path.exists(path):
        line = f"### {title}\n\n❌ No test report ({path}) -- PHPUnit did not run.\n"
        print(line)
        if summary:
            with open(summary, "a", encoding="utf-8") as fh:
                fh.write(line)
        return 1

    root = ET.parse(path).getroot()
    suite = root if root.tag == "testsuite" else root.find("testsuite")
    if suite is None:
        suite = root

    tests = int(suite.get("tests", 0))
    assertions = int(suite.get("assertions", 0))
    failures = int(suite.get("failures", 0))
    errors = int(suite.get("errors", 0))
    skipped = int(suite.get("skipped", 0))

    ok = tests > 0 and failures == 0 and errors == 0
    line = (
        f"### {title}\n\n"
        f"{'✅' if ok else '❌'} **{tests} tests**, {assertions} assertions, "
        f"{failures} failures, {errors} errors, {skipped} skipped\n"
    )
    print(line)
    if summary:
        with open(summary, "a", encoding="utf-8") as fh:
            fh.write(line)

    return 0 if tests > 0 else 1


if __name__ == "__main__":
    sys.exit(main())
