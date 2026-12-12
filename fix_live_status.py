#!/usr/bin/env python3
import re

files_changed = []

# 1. api/live_session.php line 63: bypass check
with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\api\\live_session.php', 'r', encoding='utf-8') as f:
    content = f.read()
old = "\$bypass = (\$isPresenter || \$canManage) && (\$session['live_status'] ?? '') === 'live';"
new = "\$bypass = (\$isPresenter || \$canManage) && liveSessionEffectiveStatus(\$session) === 'live';"
if old in content:
    content = content.replace(old, new)
    files_changed.append('api/live_session.php')
    print("Replaced api/live_session.php line 63")
else:
    print("api/live_session.php line 63: old text not found")

with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\api\\live_session.php', 'w', encoding='utf-8') as f:
    f.write(content)

# 2. modules/sessions/classroom.php lines 63 and 107
with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\modules\\sessions\\classroom.php', 'r', encoding='utf-8') as f:
    content = f.read()

old1 = "\$bypass    = (\$presenter || \$manager) && (\$sess['live_status'] ?? '') === 'live';"
new1 = "\$bypass    = (\$presenter || \$manager) && liveSessionEffectiveStatus(\$sess) === 'live';"
if old1 in content:
    content = content.replace(old1, new1)
    print("Replaced classroom.php line 63")
else:
    print("classroom.php line 63: old text not found")

old2 = "\$managerBypass = (\$isPresenter || \$canManage) && (\$sess['live_status'] ?? '') === 'live';"
new2 = "\$managerBypass = (\$isPresenter || \$canManage) && liveSessionEffectiveStatus(\$sess) === 'live';"
if old2 in content:
    content = content.replace(old2, new2)
    print("Replaced classroom.php line 107")
else:
    print("classroom.php line 107: old text not found")

with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\modules\\sessions\\classroom.php', 'w', encoding='utf-8') as f:
    f.write(content)

# 3. modules/sessions/index.php line 445: session list display
with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\modules\\sessions\\index.php', 'r', encoding='utf-8') as f:
    content = f.read()

# The line $live = (string)($s['live_status'] ?? 'ended'); inside the foreach
old3 = "\$live = (string)(\$s['live_status'] ?? 'ended');"
new3 = "\$live = liveSessionEffectiveStatus(\$s);"
if old3 in content:
    content = content.replace(old3, new3)
    print("Replaced index.php line 445 (live status in list)")
else:
    print("index.php line 445: old text not found - checking actual content")
    # Show what's actually there
    idx = content.find(old3.replace("$s['live_status']", "$s[live_status]"))
    if idx >= 0:
        print(f"  Found variant at position {idx}")
    else:
        # Try to find the line
        lines = content.split('\n')
        for i, line in enumerate(lines):
            if 'live_status' in line and 'ended' in line:
                print(f"  Line {i+1}: {repr(line[:80])}")

with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\modules\\sessions\\index.php', 'w', encoding='utf-8') as f:
    f.write(content)

# 4. modules/sessions/join.php line 159: manager bypass
with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\modules\\sessions\\join.php', 'r', encoding='utf-8') as f:
    content = f.read()

old4 = "\$managerBypass = (\$isPresenter || \$canManage) && (\$session['live_status'] ?? '') === 'live';"
new4 = "\$managerBypass = (\$isPresenter || \$canManage) && liveSessionEffectiveStatus(\$session) === 'live';"
if old4 in content:
    content = content.replace(old4, new4)
    print("Replaced join.php line 159")
else:
    print("join.php line 159: old text not found")

with open('C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\modules\\sessions\\join.php', 'w', encoding='utf-8') as f:
    f.write(content)

print(f"\nFiles changed: {files_changed}")
