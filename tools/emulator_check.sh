#!/usr/bin/env bash
# Installs the APK on the emulator, opens it, and prints the crash log.
set -x
adb wait-for-device
adb shell settings put global window_animation_scale 0
adb install -r app.apk
adb logcat -c
adb shell monkey -p tz.co.skytanzania.vidzora -c android.intent.category.LAUNCHER 1
sleep 30
echo "===== PROCESS ====="
adb shell pidof tz.co.skytanzania.vidzora || echo "APP NOT RUNNING (crashed or closed)"
echo "===== CRASH LINES ====="
adb logcat -d -b crash || true
adb logcat -d | grep -E "AndroidRuntime|FATAL|flutter|Flutter|DartVM|libc |DEBUG  |vidzora|Ads|MobileAds|E/" | tail -400
adb exec-out screencap -p > screen.png
adb logcat -d > full_logcat.txt
exit 0
