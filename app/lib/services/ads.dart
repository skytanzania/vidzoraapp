import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart' hide AppState;

import '../app_state.dart';

/// Rewarded ads. Credits are granted by the SERVER after Google calls the
/// AdMob server-side-verification URL (api.php/admob-ssv) — never by the app.
class AdsService extends ChangeNotifier {
  AdsService(this.state);
  final AppState state;

  bool _sdkReady = false;
  bool _loading = false;
  RewardedAd? _ad;

  bool get ready => _ad != null;

  /// Ask for consent where required (EEA/UK), then start the SDK.
  void init() {
    final params = ConsentRequestParameters();
    ConsentInformation.instance.requestConsentInfoUpdate(params, () {
      ConsentForm.loadAndShowConsentFormIfRequired((FormError? _) => _startSdk());
    }, (FormError _) => _startSdk());
  }

  Future<void> _startSdk() async {
    if (_sdkReady) return;
    try {
      if (!await ConsentInformation.instance.canRequestAds()) return;
    } catch (_) {}
    await MobileAds.instance.initialize();
    _sdkReady = true;
    load();
  }

  void load() {
    final unit = state.rewardedUnitId;
    final user = state.user;
    if (!_sdkReady || _loading || _ad != null || unit.isEmpty || user == null) return;
    _loading = true;
    RewardedAd.load(
      adUnitId: unit,
      request: const AdRequest(),
      rewardedAdLoadCallback: RewardedAdLoadCallback(
        onAdLoaded: (ad) {
          _loading = false;
          ad.setServerSideOptions(ServerSideVerificationOptions(userId: '${user.id}', customData: 'vidzora'));
          _ad = ad;
          notifyListeners();
        },
        onAdFailedToLoad: (err) {
          _loading = false;
          notifyListeners();
          Timer(const Duration(seconds: 45), load);
        },
      ),
    );
  }

  /// Shows the ad. Returns true if the user watched to the end.
  Future<bool> show() async {
    final ad = _ad;
    if (ad == null) {
      load();
      return false;
    }
    final done = Completer<bool>();
    var earned = false;
    ad.fullScreenContentCallback = FullScreenContentCallback(
      onAdDismissedFullScreenContent: (a) {
        a.dispose();
        if (!done.isCompleted) done.complete(earned);
      },
      onAdFailedToShowFullScreenContent: (a, e) {
        a.dispose();
        if (!done.isCompleted) done.complete(false);
      },
    );
    _ad = null;
    notifyListeners();
    await ad.show(onUserEarnedReward: (ad, reward) => earned = true);
    final result = await done.future;
    load();
    if (result) {
      // Google calls our server a moment after the reward; refresh the balance twice.
      Future<void> refresh() async {
        try {
          await state.refreshMe();
        } catch (_) {}
      }

      Timer(const Duration(seconds: 3), refresh);
      Timer(const Duration(seconds: 9), refresh);
    }
    return result;
  }
}
