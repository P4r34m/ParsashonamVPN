import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

val signingFile = rootProject.file("key.properties")
val stagingSigning = providers.gradleProperty("useStagingDebugSigner").orNull == "true"
val signingProperties = Properties()
if (signingFile.isFile) {
    signingFile.inputStream().use { signingProperties.load(it) }
}

android {
    namespace = "com.freevpn.freevpn"
    compileSdk = 36            // androidx.core 1.17.0 نیازمند SDK 36 (+ AGP 8.9.1)
    ndkVersion = "28.2.13676358"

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

    signingConfigs {
        if (signingFile.isFile) {
            create("release") {
                storeFile = rootProject.file(signingProperties.getProperty("storeFile"))
                storePassword = signingProperties.getProperty("storePassword")
                keyAlias = signingProperties.getProperty("keyAlias")
                keyPassword = signingProperties.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = when {
                signingFile.isFile -> signingConfigs.getByName("release")
                stagingSigning -> signingConfigs.getByName("debug")
                else -> null
            }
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

tasks.matching { it.name == "packageRelease" || it.name == "packageReleaseBundle" }.configureEach {
    doFirst {
        check(signingFile.isFile || stagingSigning) {
            "Set android/key.properties for release signing or explicitly select the staging signer."
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

dependencies {
    implementation(project(":flutter_secure_storage"))
}

flutter {
    source = "../.."
}
