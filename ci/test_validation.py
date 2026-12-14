import tempfile
import unittest
from pathlib import Path

from validation import validation_profile


class ValidationTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.plugin = self.root / "provconnect"
        self.plugin.mkdir()
        for name in ("hook.php", "logo.png"):
            (self.plugin / name).touch()
        self.set_version("0.0.1")

    def set_version(self, version):
        (self.plugin / "setup.php").write_text(f"define('PROVCONNECT_VERSION', '{version}');")
        (self.plugin / "provconnect.xml").write_text(
            f"<root><key>provconnect</key><versions><version><num>{version}</num></version></versions></root>")

    def test_original_layout(self):
        self.assertEqual(validation_profile(self.root), "legacy")

    def test_incomplete_legacy_plugin(self):
        (self.plugin / "hook.php").unlink()
        with self.assertRaisesRegex(ValueError, "hook.php"):
            validation_profile(self.root)

    def test_inconsistent_metadata(self):
        (self.plugin / "setup.php").write_text("define('PROVCONNECT_VERSION', '1.0.0');")
        with self.assertRaisesRegex(ValueError, "metadata"):
            validation_profile(self.root)

    def test_partial_toolchain_cannot_select_legacy(self):
        (self.root / "composer.json").touch()
        with self.assertRaisesRegex(ValueError, "composer.lock"):
            validation_profile(self.root)

    def test_full_toolchain_and_missing_prerequisites(self):
        self.set_version("1.0.0")
        files = ("composer.json", "composer.lock", "tools/update-locales.py",
                 "tools/build-release.php", "tests/compose.yml", "tests/run-matrix.ps1")
        for name in files:
            path = self.root / name
            path.parent.mkdir(exist_ok=True)
            path.touch()
        self.assertEqual(validation_profile(self.root), "full")
        for name in files:
            with self.subTest(name=name):
                path = self.root / name
                path.unlink()
                with self.assertRaisesRegex(ValueError, name):
                    validation_profile(self.root)
                path.touch()
