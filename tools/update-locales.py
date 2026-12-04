"""Extract plugin strings and build deterministic gettext catalogues (stdlib only)."""
from pathlib import Path
import json
import re
import struct
import sys

root = Path(__file__).resolve().parents[1]
plugin = root / 'provconnect'
messages = set()
for path in plugin.rglob('*'):
    if path.suffix not in ('.php', '.twig'):
        continue
    for text in re.findall(r"__\(\s*'((?:\\.|[^'\\])*)'\s*,\s*'provconnect'", path.read_text(encoding='utf-8-sig')):
        messages.add(text.replace("\\'", "'").replace('\\\\', '\\'))
# Display labels held in constants must keep their submitted/API values stable.
messages.update(['Ready', 'Ambiguous', 'Conflict', 'Unmatched', 'Excluded', 'Linked', 'Machine name', 'MAC address', 'BIOS serial number', 'Potential matches first, then name', 'Device name (A–Z)'])
translations = json.loads((root / 'tools/translations.fr.json').read_text(encoding='utf-8'))
locales = plugin / 'locales'
locales.mkdir(exist_ok=True)
version = re.search(r"define\('PROVCONNECT_VERSION', '([^']+)'\)", (plugin / 'setup.php').read_text(encoding='utf-8')).group(1)
header = f'Project-Id-Version: provconnect {version}\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n'

def write_po(path, entries):
    entries = [
        'msgid ' + json.dumps(key, ensure_ascii=False) + '\nmsgstr ' + json.dumps(value, ensure_ascii=False)
        for key, value in entries.items()
    ]
    path.write_text('\n\n'.join(entries) + '\n', encoding='utf-8')

def write_mo(path, entries):
    entries = sorted(entries.items())
    ids = [key.encode('utf-8') for key, value in entries]
    values = [value.encode('utf-8') for key, value in entries]
    count = len(ids)
    start = 28 + count * 16
    original_data = b'\0'.join(ids) + b'\0'
    translated_data = b'\0'.join(values) + b'\0'
    offsets = []
    position = start
    for text in ids:
        offsets.append((len(text), position))
        position += len(text) + 1
    position = start + len(original_data)
    for text in values:
        offsets.append((len(text), position))
        position += len(text) + 1
    path.write_bytes(struct.pack('<7I', 0x950412de, 0, count, 28, 28 + count * 8, 0, 0) + b''.join(struct.pack('<2I', *offset) for offset in offsets) + original_data + translated_data)

english = {'': header + 'Language: en_GB\nPlural-Forms: nplurals=2; plural=(n != 1);\n'}
english.update({key: key for key in sorted(messages)})
french = {'': header + 'Language: fr_FR\nPlural-Forms: nplurals=2; plural=(n > 1);\n'}
french.update({key: translations[key] for key in sorted(messages) if translations.get(key)})
write_po(locales / 'provconnect.pot', {'': header} | {key: '' for key in sorted(messages)})
write_po(locales / 'en_GB.po', english)
write_po(locales / 'fr_FR.po', {'': french['']} | {key: translations.get(key, '') for key in sorted(messages)})
write_mo(locales / 'en_GB.mo', english)
write_mo(locales / 'fr_FR.mo', french)
missing = sorted(messages - translations.keys())
print(f'{len(messages)} messages; {len(missing)} French translations pending')
if missing:
    (root / 'tools/untranslated.fr.json').write_text(json.dumps(missing, ensure_ascii=False, indent=2), encoding='utf-8')
    sys.exit(1)
else:
    (root / 'tools/untranslated.fr.json').unlink(missing_ok=True)
