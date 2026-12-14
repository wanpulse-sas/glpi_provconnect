"""Compare the release tarball against the checked-out plugin."""
import hashlib
import re
import tarfile
import xml.etree.ElementTree as ET
from pathlib import Path


def check_package():
    metadata = ET.parse("provconnect/provconnect.xml")
    version = metadata.findtext("versions/version/num", "")
    if not re.fullmatch(r"\d+\.\d+\.\d+", version):
        raise ValueError("Invalid version")
    archive = Path(f"dist/glpi-provconnect-{version}.tar.gz")
    checksum = archive.with_suffix(".gz.sha256")
    expected = hashlib.sha256(archive.read_bytes()).hexdigest() + "  " + archive.name
    if checksum.read_text().strip() != expected:
        raise ValueError("Archive checksum mismatch")

    sources = {p.as_posix(): p for p in Path("provconnect").rglob("*") if p.is_file()}
    for name in ("LICENSE", "README.md", "CHANGELOG.md", "docs/provconnect-webhooks.md"):
        sources["provconnect/" + name] = Path(name)
    with tarfile.open(archive, "r:gz") as package:
        for entry in package:
            source = sources.pop(entry.name, None)
            if not entry.isfile() or not source or source.is_symlink():
                raise ValueError(f"Unexpected package entry: {entry.name}")
            if package.extractfile(entry).read() != source.read_bytes():
                raise ValueError(f"Incorrect content: {entry.name}")
    if sources:
        raise ValueError(f"Missing files: {sorted(sources)}")
    return version, archive, checksum


if __name__ == "__main__":
    print("Verified package", check_package()[1])
