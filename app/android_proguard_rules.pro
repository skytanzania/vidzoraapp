# Keep rules for VIDZORA (used if code shrinking is ever turned back on).
# WorkManager (pulled in by Google Mobile Ads) creates its Room database by reflection.
-keep class androidx.work.** { *; }
-keep class * extends androidx.room.RoomDatabase { <init>(); }
-keep class androidx.room.** { *; }
# Google Play Billing and Mobile Ads
-keep class com.android.billingclient.** { *; }
-keep class com.google.android.gms.ads.** { *; }
-dontwarn com.google.android.play.core.**
