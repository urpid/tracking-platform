import java.io.File
import java.util.Properties

plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

val defaultKeystorePropertiesFile =
    rootProject.projectDir.toPath()
        .resolve("../../..")
        .normalize()
        .resolve("private(no-git)/android-signing/android-keystore.properties")
        .toFile()
val keystorePropertiesFile =
    System.getenv("TRACKING_ANDROID_KEYSTORE_PROPERTIES")
        ?.trim()
        ?.takeIf { it.isNotEmpty() }
        ?.let(::File)
        ?: defaultKeystorePropertiesFile
val releaseSigningProps = Properties().apply {
    if (keystorePropertiesFile.isFile) {
        keystorePropertiesFile.inputStream().use { load(it) }
    }
}
val releaseStorePath = releaseSigningProps.getProperty("storeFile")?.trim().orEmpty()
val releaseStoreFile = if (releaseStorePath.isNotEmpty()) {
    val raw = File(releaseStorePath)
    if (raw.isAbsolute) raw else File(keystorePropertiesFile.parentFile, releaseStorePath)
} else {
    null
}
val hasReleaseSigning =
    releaseStoreFile != null &&
        releaseStoreFile.isFile &&
        !releaseSigningProps.getProperty("storePassword").isNullOrBlank() &&
        !releaseSigningProps.getProperty("keyAlias").isNullOrBlank() &&
        !releaseSigningProps.getProperty("keyPassword").isNullOrBlank()

android {
    namespace = "justweird.trackingplatform"
    compileSdk = 36
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_17.toString()
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "justweird.trackingplatform"
        // Android 6.0+ required for runtime location permissions and Keystore AES-GCM
        minSdk = 24
        targetSdk = 36
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        if (hasReleaseSigning) {
            create("release") {
                storeFile = releaseStoreFile
                storePassword = releaseSigningProps.getProperty("storePassword")
                keyAlias = releaseSigningProps.getProperty("keyAlias")
                keyPassword = releaseSigningProps.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = if (hasReleaseSigning) {
                signingConfigs.getByName("release")
            } else {
                // Fallback auf Debug-Signatur für lokale Test-Builds ohne Keystore-Konfiguration
                signingConfigs.getByName("debug")
            }
        }
    }
}

flutter {
    source = "../.."
}

dependencies {
    implementation("androidx.core:core-ktx:1.15.0")
    implementation("androidx.work:work-runtime-ktx:2.10.0")
    implementation("com.google.android.gms:play-services-location:21.3.0")

    testImplementation("junit:junit:4.13.2")
    testImplementation("org.json:json:20240303")
}
