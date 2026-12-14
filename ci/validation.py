"""Select checks from the plugin layout, independently of the branch name."""
import re
import xml.etree.ElementTree as ET
from pathlib import Path


def validation_profile(root):
    plugin = root / "provconnect"
    base = {"setup.php", "hook.php", "provconnect.xml", "logo.png"}
    for name in sorted(base):
        if not (plugin / name).is_file():
            raise ValueError(f"Missing plugin file: provconnect/{name}")

    xml = ET.parse(plugin / "provconnect.xml")
    version = xml.findtext("versions/version/num", "")
    setup = (plugin / "setup.php").read_text(encoding="utf-8")
    if (xml.findtext("key") != "provconnect" or not re.fullmatch(r"\d+\.\d+\.\d+", version)
            or f"define('PROVCONNECT_VERSION', '{version}')" not in setup):
        raise ValueError("Invalid or inconsistent plugin metadata")

    # Only the original four-file distribution may omit the entire test toolchain.
    if (version == "0.0.1" and {p.name for p in plugin.iterdir()} == base
            and not any((root / p).exists() for p in ("composer.json", "composer.lock", "tests", "tools"))):
        return "legacy"

    required = ("composer.json", "composer.lock", "tools/update-locales.py",
                "tools/build-release.php", "tests/compose.yml", "tests/run-matrix.ps1")
    missing = [name for name in required if not (root / name).is_file()]
    if missing:
        raise ValueError("Incomplete validation toolchain: " + ", ".join(missing))
    return "full"


if __name__ == "__main__":
    print(validation_profile(Path.cwd()))
