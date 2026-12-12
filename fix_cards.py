#!/usr/bin/env python3
import re

with open(r'C:\Users\USER\Desktop\Ymdep-project1\htdocs\includes\live_session_cards.php', 'r', encoding='utf-8') as f:
    content = f.read()

# The actual content from line 51 uses single quotes
old1 = "          $lsLive = (string)($ls['live_status'] ?? 'ended');"
new1 = "          $lsLive   = liveSessionEffectiveStatus($ls);"

old2 = "          $lsWin  = liveSessionWindow($ls);"
new2 = "          $lsWin    = liveSessionWindow($ls);"

old3 = "          $lsJoin = liveSessionJoinCheck($ls);"
new3 = "          $lsJoin   = liveSessionJoinCheck($ls);"

print(f"Looking for old1: {repr(old1)}")
print(f"In content: {old1 in content}")

if old1 in content:
    content = content.replace(old1, new1)
    print("Replaced old1")
else:
    # Debug: show what's on line 51
    lines = content.split('\n')
    for i in range(49, 53):
        print(f"Line {i+1}: {repr(lines[i])}")

if old2 in content:
    content = content.replace(old2, new2)
    print("Replaced old2")
else:
    print("old2 not found")

if old3 in content:
    content = content.replace(old3, new3)
    print("Replaced old3")
else:
    print("old3 not found")

with open(r'C:\Users\USER\Desktop\Ymdep-project1\htdocs\includes\live_session_cards.php', 'w', encoding='utf-8') as f:
    f.write(content)
print("File written successfully")
