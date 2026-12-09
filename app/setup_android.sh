#!/usr/bin/env bash
# VIDZORA AI STUDIO — one-time Android project setup.
# Run from this folder:   bash setup_android.sh
# Needs Flutter 3.38+ (Dart 3.10+) and Android Studio / Android SDK installed.
set -e
cd "$(dirname "$0")"

echo "==> Keeping our AndroidManifest.xml"
cp android/app/src/main/AndroidManifest.xml /tmp/vidzora_manifest.xml

echo "==> Generating the Android project files"
flutter create --org tz.co.skytanzania --project-name vidzora --platforms android .
cp /tmp/vidzora_manifest.xml android/app/src/main/AndroidManifest.xml
rm -f test/widget_test.dart   # template test refers to the counter demo app

echo "==> Setting minSdk 24 and release signing (key.properties)"
python3 - <<'PY'
import pathlib, re, sys
kts = pathlib.Path('android/app/build.gradle.kts')
groovy = pathlib.Path('android/app/build.gradle')
if kts.exists():
    s = kts.read_text()
    s = re.sub(r'minSdk\s*=\s*flutter\.minSdkVersion', 'minSdk = 24', s)
    if 'keystoreProperties' not in s:
        s = 'import java.util.Properties\nimport java.io.FileInputStream\n\n' + s
        s = s.replace('android {', '''val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")
if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(FileInputStream(keystorePropertiesFile))
}

android {''', 1)
        s = s.replace('    buildTypes {', '''    signingConfigs {
        create("release") {
            if (keystorePropertiesFile.exists()) {
                keyAlias = keystoreProperties["keyAlias"] as String
                keyPassword = keystoreProperties["keyPassword"] as String
                storeFile = file(keystoreProperties["storeFile"] as String)
                storePassword = keystoreProperties["storePassword"] as String
            }
        }
    }

    buildTypes {''', 1)
        s = re.sub(r'signingConfig\s*=\s*signingConfigs\.getByName\("debug"\)',
                   'signingConfig = if (keystorePropertiesFile.exists()) signingConfigs.getByName("release") else signingConfigs.getByName("debug")', s)
    if 'isMinifyEnabled' not in s:
        # R8 shrinking removed WorkManager's database class (used by AdMob) -> crash on launch.
        s = re.sub(r'(signingConfig = if \(keystorePropertiesFile\.exists\(\)\)[^\n]*\n)',
                   r'\1            isMinifyEnabled = false\n            isShrinkResources = false\n            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")\n', s, count=1)
        if 'isMinifyEnabled' not in s:
            sys.exit('could not disable minify in build.gradle.kts')
    if 'checkReleaseBuilds' not in s:
        # Android lint can crash on some plugin sources; it is not needed to build
        s = s.replace('    buildTypes {', '''    lint {
        checkReleaseBuilds = false
        abortOnError = false
    }

    buildTypes {''', 1)
    kts.write_text(s)
    print('   patched build.gradle.kts')
elif groovy.exists():
    s = groovy.read_text()
    s = re.sub(r'minSdk(Version)?\s*(=)?\s*flutter\.minSdkVersion', 'minSdkVersion 24', s)
    groovy.write_text(s)
    print('   patched minSdk in build.gradle — add release signing by hand (see README)')
else:
    sys.exit('build.gradle not found')
PY

cp android_proguard_rules.pro android/app/proguard-rules.pro

echo "==> Getting packages"
flutter pub get

echo "==> Making launcher icons"
dart run flutter_launcher_icons

echo "==> Checking code"
flutter analyze || true
flutter test

echo ""
echo "Done. Next:"
echo "  flutter run                      # test on a phone"
echo "  flutter build appbundle --release  # .aab for Google Play"
