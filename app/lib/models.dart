int _int(dynamic v) => v is int ? v : int.tryParse('$v') ?? 0;
List<String> _strList(dynamic v) => v is List ? v.map((e) => '$e').toList() : <String>[];

class User {
  User({
    required this.id,
    required this.email,
    required this.name,
    required this.lang,
    required this.credits,
    required this.isPro,
    required this.proUntil,
    required this.accountRef,
    required this.adsToday,
  });

  final int id;
  final String email;
  final String name;
  final String lang;
  final int credits;
  final bool isPro;
  final String? proUntil;
  final String accountRef;
  final int adsToday;

  factory User.fromJson(Map<String, dynamic> j) => User(
        id: _int(j['id']),
        email: '${j['email'] ?? ''}',
        name: '${j['name'] ?? ''}',
        lang: '${j['lang'] ?? 'en'}',
        credits: _int(j['credits']),
        isPro: j['is_pro'] == true,
        proUntil: j['pro_until']?.toString(),
        accountRef: '${j['account_ref'] ?? ''}',
        adsToday: _int(j['ads_today']),
      );

  User copyWith({int? credits}) => User(
        id: id,
        email: email,
        name: name,
        lang: lang,
        credits: credits ?? this.credits,
        isPro: isPro,
        proUntil: proUntil,
        accountRef: accountRef,
        adsToday: adsToday,
      );
}

class AiModel {
  AiModel({
    required this.code,
    required this.name,
    required this.mode,
    required this.durations,
    required this.aspects,
    required this.creditsPerSec,
    required this.proOnly,
    required this.badge,
    required this.description,
  });

  final String code;
  final String name;
  final String mode; // t2v | i2v
  final List<String> durations;
  final List<String> aspects;
  final int creditsPerSec;
  final bool proOnly;
  final String badge;
  final String description;

  int costFor(String duration) => creditsPerSec * (int.tryParse(duration) ?? 5);

  factory AiModel.fromJson(Map<String, dynamic> j) => AiModel(
        code: '${j['code']}',
        name: '${j['name']}',
        mode: '${j['mode']}',
        durations: _strList(j['durations']).isEmpty ? ['5'] : _strList(j['durations']),
        aspects: _strList(j['aspects']),
        creditsPerSec: _int(j['credits_per_sec']),
        proOnly: j['pro_only'] == true,
        badge: '${j['badge'] ?? ''}',
        description: '${j['description'] ?? ''}',
      );
}

class ServerProduct {
  ServerProduct({required this.productId, required this.kind, required this.credits, required this.title, required this.badge});
  final String productId;
  final String kind; // consumable | subscription
  final int credits;
  final String title;
  final String badge;

  bool get isSubscription => kind == 'subscription';

  factory ServerProduct.fromJson(Map<String, dynamic> j) => ServerProduct(
        productId: '${j['product_id']}',
        kind: '${j['kind']}',
        credits: _int(j['credits']),
        title: '${j['title'] ?? ''}',
        badge: '${j['badge'] ?? ''}',
      );
}

class Job {
  Job({
    required this.id,
    required this.model,
    required this.mode,
    required this.prompt,
    required this.style,
    required this.aspect,
    required this.duration,
    required this.cost,
    required this.status,
    required this.videoUrl,
    required this.imageUrl,
    required this.error,
    required this.refunded,
    required this.createdAt,
  });

  final String id;
  final String model;
  final String mode;
  final String prompt;
  final String style;
  final String aspect;
  final String duration;
  final int cost;
  final String status; // queued | processing | completed | failed
  final String videoUrl;
  final String imageUrl;
  final String error;
  final bool refunded;
  final String createdAt;

  bool get isPending => status == 'queued' || status == 'processing';
  bool get isDone => status == 'completed';
  bool get isFailed => status == 'failed';

  double get aspectValue {
    final p = aspect.split(':');
    if (p.length == 2) {
      final a = double.tryParse(p[0]) ?? 16, b = double.tryParse(p[1]) ?? 9;
      if (a > 0 && b > 0) return a / b;
    }
    return 1;
  }

  factory Job.fromJson(Map<String, dynamic> j) => Job(
        id: '${j['id']}',
        model: '${j['model'] ?? ''}',
        mode: '${j['mode'] ?? 't2v'}',
        prompt: '${j['prompt'] ?? ''}',
        style: '${j['style'] ?? ''}',
        aspect: '${j['aspect'] ?? ''}',
        duration: '${j['duration'] ?? ''}',
        cost: _int(j['cost']),
        status: '${j['status'] ?? 'queued'}',
        videoUrl: '${j['video_url'] ?? ''}',
        imageUrl: '${j['image_url'] ?? ''}',
        error: '${j['error'] ?? ''}',
        refunded: j['refunded'] == true,
        createdAt: '${j['created_at'] ?? ''}',
      );
}
