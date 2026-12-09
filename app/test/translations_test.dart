import 'package:flutter_test/flutter_test.dart';
import 'package:vidzora/l10n.dart';

void main() {
  test('every language has every English key', () {
    final t = translationsForTest;
    final en = t['en']!.keys.toSet();
    for (final lang in supportedLanguages.keys) {
      expect(t[lang], isNotNull, reason: 'missing language $lang');
      expect(t[lang]!.keys.toSet(), en, reason: 'keys differ in $lang');
    }
  });
}
