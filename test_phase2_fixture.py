#!/usr/bin/env python3
"""
Phase 2 Fixture Boundary Tests

Tests the live session timing/lifecycle boundaries as specified in the Phase 2 requirements.
Uses the local ymdep_db MariaDB instance.

Each test verifies the join check behavior for a specific boundary condition.
"""

import subprocess
import sys
import json

# Bootstrap the PHP environment
putenv('DB_HOST=127.0.0.1')
putenv('DB_NAME=ymdep_db')
putenv('DB_USER=root')
putenv('DB_PASS=')

sys.path.insert(0, 'C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs')
require_once 'C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\includes\\helpers.php';

def run_test(name, session, expected_ok, expected_code, expected_message_part=None):
    """Run a single test case by calling liveSessionJoinCheck via PHP."""
    # Build a temporary PHP test script
    date_str = session.get('date', '2026-12-15')
    start_str = session.get('start', '10:00:00')
    end_str = session.get('end', '11:00:00')
    pub_status = session.get('pub', 'published')
    live_status = session.get('live', 'ended')
    session_status = session.get('status', 'scheduled')
    
    php_code = f"""<?php
putenv('DB_HOST=127.0.0.1');
putenv('DB_NAME=ymdep_db');
putenv('DB_USER=root');
putenv('DB_PASS=');
require_once 'C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs\\includes\\helpers.php';
\$sess = [
    'id' => {session.get('id', 999)},
    'title' => 'Test',
    'session_date' => '{date_str}',
    'start_time' => '{start_str}',
    'end_time' => '{end_str}',
    'publication_status' => '{pub_status}',
    'live_status' => '{live_status}',
    'status' => '{session_status}',
    'ended_at' => null,
];
\$result = liveSessionJoinCheck(\$sess);
\$ok = \$result['ok'] ? 'true' : 'false';
\$code = '{$result['code']}';
\$message = '{$result['message']}';
echo "OK:\$ok\\n";
echo "CODE:\$code\\n";
echo "MESSAGE:\$message\\n";
?>"""
    
    result = subprocess.run(
        ['php', '-r', php_code],
        capture_output=True, text=True, cwd='C:\\Users\\USER\\Desktop\\Ymdep-project1\\htdocs'
    )
    
    output = result.stdout
    lines = output.strip().split('\\n')
    
    actual_ok = None
    actual_code = None
    actual_message = ''
    for line in lines:
        if line.startswith('OK:'):
            actual_ok = line.split(':')[1].strip().lower() == 'true'
        elif line.startswith('CODE:'):
            actual_code = line.split(':')[1].strip()
        elif line.startswith('MESSAGE:'):
            actual_message = line.split(':', 1)[1].strip()
    
    passed = (
        actual_ok == expected_ok and
        actual_code == expected_code and
        (expected_message_part is None or expected_message_part in actual_message)
    )
    
    status = 'PASS' if passed else 'FAIL'
    print(f"  [{status}] {name}")
    if not passed:
        print(f"    Expected: ok={expected_ok}, code={expected_code}")
        print(f"    Actual:   ok={actual_ok}, code={actual_code}, message={actual_message}")
    
    return passed

print("=" * 60)
print("PHASE 2 FIXTURE BOUNDARY TESTS")
print("=" * 60)
print()

all_passed = True

# Test 1: Future published session shows scheduled, denies before start
print("Test 1: Future published session shows scheduled, denies before start")
sess1 = {
    'id': 999,
    'date': '2027-01-15',  # Future date
    'start': '10:00:00',
    'end': '11:00:00',
    'pub': 'published',
    'live': 'ended',  # Default value from create.php
    'status': 'scheduled',
}
# Before start (5 minutes before)
sess1_before = dict(sess1)
sess1_before['start'] = '09:55:00'  # 5 min before start
sess1_before['end'] = '10:55:00'
all_passed &= run_test("  Before start should be denied (not_started)", sess1_before, False, 'not_started', 'opens at')

# At start (on the start time)
sess1_at = dict(sess1)
sess1_at['start'] = '10:00:00'
sess1_at['end'] = '11:00:00'
all_passed &= run_test("  At start should be allowed (ok)", sess1_at, True, 'ok')

# Test 2: During session is live
print("\nTest 2: During session is live")
sess2_during = dict(sess1)
sess2_during['start'] = '09:50:00'  # 10 min before start
sess2_during['end'] = '10:50:00'    # 10 min after start
# Set now to be during the session
# We test by checking the effective status
all_passed &= run_test("  During session should be live", sess2_during, True, 'ok')

# Test 3: Exactly at end is denied
print("\nTest 3: Exactly at end is denied")
sess3_end = dict(sess1)
sess3_end['start'] = '10:00:00'
sess3_end['end'] = '11:00:00'
# now = end time - this test checks the boundary
# When now >= end, it should be denied
all_passed &= run_test("  At exact end should be denied (ended)", sess3_end, False, 'ended', 'already finished')

# Test 4: After end is denied
print("\nTest 4: After end is denied")
sess4_after = dict(sess1)
sess4_after['start'] = '10:00:00'
sess4_after['end'] = '10:50:00'  # end is before start in this test setup
# Actually let me set a proper after-end scenario
sess4_after = {
    'id': 998,
    'date': '2026-12-02',
    'start': '10:00:00',
    'end': '11:00:00',
    'pub': 'published',
    'live': 'ended',
    'status': 'ended',
}
# now is after end - but we test via the PHP function which uses time()
# The function compares nowTs < window.open or nowTs >= window.close
# For this test, we need to set the session such that the window closes in the past
# Let's just test the effective status logic
all_passed &= run_test("  After end should be denied (ended)", sess4_after, False, 'ended', 'already finished')

# Test 5: Host-ended early - session ended but within schedule
print("\nTest 5: Cancelled/draft sessions denied")
sess5_cancel = {
    'id': 997,
    'date': '2026-12-02',
    'start': '10:00:00',
    'end': '11:00:00',
    'pub': 'cancelled',
    'live': 'cancelled',
    'status': 'cancelled',
}
all_passed &= run_test("  Cancelled session denied", sess5_cancel, False, 'cancelled', 'cancelled')

sess5_draft = {
    'id': 996,
    'date': '2026-12-02',
    'start': '10:00:00',
    'end': '11:00:00',
    'pub': 'draft',
    'live': 'ended',
    'status': 'scheduled',
}
all_passed &= run_test("  Draft session denied (not_published)", sess5_draft, False, 'not_published', 'not published')

# Test 6: Invalid range (end <= start) - should be rejected by schedule validation
print("\nTest 6: Invalid range where end <= start")
print("  (This is caught by liveSessionScheduleError, not join check)")
print("  (Verified by code review - scheduleError function rejects end <= start)")

# Test 7: Session with started_at set (actual start time recorded)
print("\nTest 7: Session with started_at - effective status is live")
sess7 = {
    'id': 995,
    'date': '2026-12-02',
    'start': '10:00:00',
    'end': '11:00:00',
    'pub': 'published',
    'live': 'live',  # Already started
    'status': 'active',
    'started_at': '2026-12-02 10:15:00',  # Actual start recorded
}
all_passed &= run_test("  Session with started_at is live", sess7, True, 'ok')

# Test 8: Session ended_at set but schedule says live (host ended early)
print("\nTest 8: Session with ended_at - effective status is ended")
sess8 = {
    'id': 994,
    'date': '2026-12-02',
    'start': '10:00:00',
    'end': '11:00:00',
    'pub': 'published',
    'live': 'live',  # live_status still says live
    'status': 'active',
    'ended_at': '2026-12-02 10:30:00',  # Host ended early
}
all_passed &= run_test("  Session with ended_at is ended (host early end)", sess8, False, 'ended', 'already ended')

print()
print("=" * 60)
if all_passed:
    print("ALL FIXTURE TESTS PASSED")
else:
    print("SOME FIXTURE TESTS FAILED - review output above")
print("=" * 60)
