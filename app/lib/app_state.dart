import 'dart:math';
import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'api.dart';
import 'l10n.dart';
import 'models.dart';

/// App-wide state: session, user, server config, language, current tab.
class AppState extends ChangeNotifier {
  late SharedPreferences _prefs;
  final Api api = Api.instance;

  bool ready = false;
  String? langCode; // null until the user picks a language
  User? user;
  List<AiModel> models = [];
  List<ServerProduct> products = [];
  Map<String, dynamic> config = {};
  String deviceId = '';
  String? configError;

  /// Bottom-navigation tab (0 create, 1 library, 2 store, 3 profile).
  final ValueNotifier<int> tab = ValueNotifier<int>(0);

  /// Bumped when a new video is created so the library reloads.
  final ValueNotifier<int> libraryVersion = ValueNotifier<int>(0);

  /// Prompt handed from a video ("reuse prompt") to the Create screen.
  final ValueNotifier<String?> reusePrompt = ValueNotifier<String?>(null);

  bool get loggedIn => user != null;
  bool get onboarded => langCode != null;
  Locale get locale => Locale(langCode ?? _deviceLang());
  int get credits => user?.credits ?? 0;

  bool get promptAssist => config['prompt_assist'] == true;
  int get adRewardCredits => (config['ad_reward_credits'] as num?)?.toInt() ?? 5;
  int get adDailyLimit => (config['ad_daily_limit'] as num?)?.toInt() ?? 5;
  String get rewardedUnitId => '${config['admob_rewarded_android'] ?? ''}';
  String get privacyUrl => '${config['privacy_url'] ?? ''}';
  String get termsUrl => '${config['terms_url'] ?? ''}';
  String get supportWhatsapp => '${config['support_whatsapp'] ?? ''}';
  String get minAppVersion => '${config['min_app_version'] ?? '1.0.0'}';

  String _deviceLang() {
    final code = ui.PlatformDispatcher.instance.locale.languageCode;
    return supportedLanguages.containsKey(code) ? code : 'en';
  }

  Future<void> init() async {
    _prefs = await SharedPreferences.getInstance();
    langCode = _prefs.getString('lang');
    deviceId = _prefs.getString('device_id') ?? '';
    if (deviceId.isEmpty) {
      final r = Random.secure();
      deviceId = List.generate(16, (_) => r.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
      await _prefs.setString('device_id', deviceId);
    }
    final token = _prefs.getString('token');
    if (token != null && token.isNotEmpty) api.token = token;

    await loadConfig();
    if (api.token != null) {
      try {
        await refreshMe();
      } on ApiException catch (e) {
        if (e.isAuth) await _clearSession();
      }
    }
    ready = true;
    notifyListeners();
  }

  Future<void> loadConfig() async {
    try {
      final j = await api.post('config');
      config = j;
      models = (j['models'] as List? ?? []).map((e) => AiModel.fromJson(e as Map<String, dynamic>)).toList();
      products = (j['products'] as List? ?? []).map((e) => ServerProduct.fromJson(e as Map<String, dynamic>)).toList();
      configError = null;
    } on ApiException catch (e) {
      if (e.isNetwork) {
        configError = 'network';
      } else if (e.code == 'maintenance') {
        configError = e.message;
      } else {
        // Server answered but not with VIDZORA JSON (api.php missing, PHP or database error…)
        configError = 'server:${e.status}:${e.message}';
      }
    }
    notifyListeners();
  }

  /// "Retry" on the connection-error screen: reload config and the logged-in user.
  Future<void> retry() async {
    await loadConfig();
    if (configError == null && api.token != null && user == null) {
      try {
        await refreshMe();
      } on ApiException catch (e) {
        if (e.isAuth) await _clearSession();
      }
    }
    notifyListeners();
  }

  Future<void> setLanguage(String code) async {
    langCode = code;
    await _prefs.setString('lang', code);
    notifyListeners();
    if (loggedIn) {
      try {
        await api.post('update_profile', {'lang': code});
      } catch (_) {}
    }
  }

  Future<void> _saveSession(Map<String, dynamic> j) async {
    api.token = j['token'] as String;
    await _prefs.setString('token', api.token!);
    user = User.fromJson(j['user'] as Map<String, dynamic>);
    notifyListeners();
  }

  Future<void> _clearSession() async {
    api.token = null;
    user = null;
    await _prefs.remove('token');
    notifyListeners();
  }

  Future<void> login(String email, String password) async {
    final j = await api.post('login', {'email': email, 'password': password, 'device': 'android'});
    await _saveSession(j);
  }

  Future<void> register(String name, String email, String password) async {
    final j = await api.post('register', {
      'name': name,
      'email': email,
      'password': password,
      'lang': langCode ?? 'en',
      'device_id': deviceId,
      'device': 'android',
    });
    await _saveSession(j);
  }

  Future<void> forgotPassword(String email) => api.post('forgot_password', {'email': email});

  Future<void> resetPassword(String email, String code, String password) async {
    final j = await api.post('reset_password', {'email': email, 'code': code, 'password': password});
    await _saveSession(j);
  }

  Future<void> refreshMe() async {
    final j = await api.post('me');
    user = User.fromJson(j['user'] as Map<String, dynamic>);
    notifyListeners();
  }

  void setCredits(int credits) {
    if (user == null || user!.credits == credits) return;
    user = user!.copyWith(credits: credits);
    notifyListeners();
  }

  void setUserFromJson(Map<String, dynamic> j) {
    user = User.fromJson(j);
    notifyListeners();
  }

  Future<void> logout() async {
    try {
      await api.post('logout');
    } catch (_) {}
    tab.value = 0;
    await _clearSession();
  }

  Future<void> deleteAccount(String password) async {
    await api.post('delete_account', {'password': password});
    tab.value = 0;
    await _clearSession();
  }

  List<AiModel> modelsFor(String mode) => models.where((m) => m.mode == mode).toList();

  /// True when the installed app is older than the server's minimum version.
  bool needsUpdate(String current) {
    List<int> parse(String v) => v.split('.').map((e) => int.tryParse(e) ?? 0).toList();
    final a = parse(current), b = parse(minAppVersion);
    for (var i = 0; i < 3; i++) {
      final x = i < a.length ? a[i] : 0, y = i < b.length ? b[i] : 0;
      if (x != y) return x < y;
    }
    return false;
  }
}
