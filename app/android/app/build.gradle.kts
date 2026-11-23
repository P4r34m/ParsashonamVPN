plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

android {
    namespace = "com.freevpn.freevpn"
    compileSdk = 36            // androidx.core 1.17.0 نیازمند SDK 36 (+ AGP 8.9.1)
    // ndkVersion حذف شد: هیچ پلاگینی native build ندارد و NDK فضای دیسک زیادی می‌گیرد

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "com.freevpn.freevpn"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion            // google_mobile_ads نیازمند ۲۳؛ StrongBox در ۲۸+ زمان اجرا guard می‌شود
        targetSdk = 34
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("debug")
        }
    }

    packaging {
        jniLibs {
            // حیاتی: flutter_v2ray فایل libtun2socks.so را با ProcessBuilder به‌عنوان یک
            // پروسه‌ی جدا اجرا می‌کند، پس باید واقعاً روی دیسک در nativeLibraryDir باشد.
            // پیش‌فرض AGP (extractNativeLibs=false) لایبرری‌ها را استخراج نمی‌کند و
            // nativeLibraryDir خالی می‌ماند → تونل «وصل» می‌شود ولی هیچ ترافیکی رد نمی‌شود.
            useLegacyPackaging = true
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}
