import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:in_app_purchase/in_app_purchase.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../api.dart';
import '../app_state.dart';
import '../models.dart';

/// Google Play Billing: credit packs (consumable) + PRO subscription.
///
/// Every purchase is verified by the server before credits are given.
/// If the server can't be reached, the purchase token is kept on the device
/// and retried later, so a paid purchase is never lost.
class BillingService extends ChangeNotifier {
  BillingService(this.state);
  final AppState state;
  final InAppPurchase _iap = InAppPurchase.instance;
  StreamSubscription<List<PurchaseDetails>>? _sub;

  bool available = false;
  bool loading = false;
  bool busy = false;
  final Map<String, ProductDetails> details = {};

  /// Called with a translation key ('purchaseSuccess', 'purchasePending', …) or a server message.
  void Function(String keyOrMessage, bool isKey)? onMessage;

  static const _pendingKey = 'pending_purchases';

  Future<void> init() async {
    _sub ??= _iap.purchaseStream.listen(_onPurchases, onError: (Object _) {});
    available = await _iap.isAvailable();
    notifyListeners();
    if (available) await loadProducts();
    unawaited(retryPending());
  }

  Future<void> loadProducts() async {
    if (!available || state.products.isEmpty) return;
    loading = true;
    notifyListeners();
    try {
      final res = await _iap.queryProductDetails(state.products.map((p) => p.productId).toSet());
      details.clear();
      for (final d in res.productDetails) {
        details.putIfAbsent(d.id, () => d); // subscriptions may return one entry per offer; keep the first
      }
    } catch (_) {}
    loading = false;
    notifyListeners();
  }

  Future<void> buy(ServerProduct product) async {
    final d = details[product.productId];
    final user = state.user;
    if (d == null || user == null || busy) return;
    busy = true;
    notifyListeners();
    final param = PurchaseParam(productDetails: d, applicationUserName: user.accountRef);
    try {
      if (product.isSubscription) {
        await _iap.buyNonConsumable(purchaseParam: param);
      } else {
        await _iap.buyConsumable(purchaseParam: param, autoConsume: true);
      }
    } catch (e) {
      busy = false;
      notifyListeners();
      onMessage?.call('purchaseFailed', true);
    }
  }

  Future<void> restore() => _iap.restorePurchases(applicationUserName: state.user?.accountRef);

  Future<void> _onPurchases(List<PurchaseDetails> list) async {
    for (final p in list) {
      switch (p.status) {
        case PurchaseStatus.pending:
          onMessage?.call('purchasePending', true);
          break;
        case PurchaseStatus.error:
          busy = false;
          onMessage?.call('purchaseFailed', true);
          break;
        case PurchaseStatus.canceled:
          busy = false;
          break;
        case PurchaseStatus.purchased:
        case PurchaseStatus.restored:
          final token = p.verificationData.serverVerificationData;
          await _savePending(p.productID, token);
          await _verify(p.productID, token, silent: p.status == PurchaseStatus.restored);
          busy = false;
          break;
      }
      if (p.pendingCompletePurchase) {
        try {
          await _iap.completePurchase(p);
        } catch (_) {}
      }
    }
    notifyListeners();
  }

  Future<bool> _verify(String productId, String token, {bool silent = false}) async {
    if (!state.loggedIn) return false;
    try {
      final j = await Api.instance.post('play_verify', {'product_id': productId, 'purchase_token': token});
      await _removePending(token);
      if (j['user'] is Map<String, dynamic>) state.setUserFromJson(j['user'] as Map<String, dynamic>);
      final credited = (j['result']?['credited'] as num?)?.toInt() ?? 0;
      if (!silent || credited > 0) onMessage?.call('purchaseSuccess', true);
      return true;
    } on ApiException catch (e) {
      // Permanent rejections: forget the token. Temporary problems: keep it for retry.
      const permanent = {'play_cancelled', 'play_wrong_account', 'play_reused', 'bad_product'};
      if (permanent.contains(e.code)) await _removePending(token);
      if (!silent) onMessage?.call(e.isNetwork ? 'networkError' : e.message, e.isNetwork);
      return false;
    }
  }

  Future<void> retryPending() async {
    final prefs = await SharedPreferences.getInstance();
    final raw = prefs.getStringList(_pendingKey) ?? [];
    for (final item in raw) {
      try {
        final m = jsonDecode(item) as Map<String, dynamic>;
        await _verify('${m['p']}', '${m['t']}', silent: true);
      } catch (_) {}
    }
  }

  Future<void> _savePending(String productId, String token) async {
    final prefs = await SharedPreferences.getInstance();
    final list = prefs.getStringList(_pendingKey) ?? [];
    final entry = jsonEncode({'p': productId, 't': token});
    if (!list.contains(entry)) {
      list.add(entry);
      await prefs.setStringList(_pendingKey, list);
    }
  }

  Future<void> _removePending(String token) async {
    final prefs = await SharedPreferences.getInstance();
    final list = prefs.getStringList(_pendingKey) ?? [];
    list.removeWhere((e) => e.contains(token));
    await prefs.setStringList(_pendingKey, list);
  }

  @override
  void dispose() {
    _sub?.cancel();
    super.dispose();
  }
}
