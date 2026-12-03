package com.hazraelectricalbike.app

import android.content.ComponentName
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.content.FileProvider
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.io.File
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest
import java.util.concurrent.Executors

class MainActivity : FlutterActivity() {
    private val worker = Executors.newSingleThreadExecutor()
    private val apk by lazy { File(filesDir, "updates/update.apk") }
    private var downloading = false

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        // Background-reliability helpers (BackgroundReliability on the Dart
        // side): who made the phone, and a jump to the OEM's own
        // autostart / battery screen, which no plugin exposes.
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "hazra_ev/device")
            .setMethodCallHandler { call, result ->
                when (call.method) {
                    "manufacturer" -> result.success(Build.MANUFACTURER ?: "")
                    "openOemSettings" -> result.success(openOemSettings())
                    else -> result.notImplemented()
                }
            }
        val channel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "hazra_ev/updater")
        channel.setMethodCallHandler { call, result ->
            when (call.method) {
                "sdk" -> result.success(Build.VERSION.SDK_INT)
                "canInstall" -> result.success(Build.VERSION.SDK_INT < 26 || packageManager.canRequestPackageInstalls())
                "download" -> {
                    if (downloading) {
                        result.error("BUSY", "An update is already downloading.", null)
                        return@setMethodCallHandler
                    }
                    val url = call.argument<String>("url")!!
                    val token = call.argument<String>("token")!!
                    val checksum = call.argument<String>("checksum")!!
                    val size = call.argument<Number>("size")!!.toLong()
                    val version = call.argument<Number>("version")!!.toLong()
                    downloading = true
                    worker.execute {
                        try {
                            require(checksum.matches(Regex("[a-fA-F0-9]{64}")) && size > 0)
                            apk.parentFile!!.mkdirs()
                            if (!validApk(checksum, size, version)) {
                                apk.delete()
                                val partial = File(apk.parentFile, "download.part")
                                val connection = URL(url).openConnection() as HttpURLConnection
                                connection.instanceFollowRedirects = false
                                connection.connectTimeout = 30000
                                connection.readTimeout = 60000
                                connection.setRequestProperty("Authorization", "Bearer $token")
                                try {
                                    require(connection.responseCode == 200) { "Download failed (${connection.responseCode}). Try again." }
                                    var received = 0L
                                    var lastProgress = -1
                                    connection.inputStream.use { input ->
                                        partial.outputStream().use { output ->
                                            val buffer = ByteArray(64 * 1024)
                                            while (true) {
                                                val count = input.read(buffer)
                                                if (count < 0) break
                                                received += count
                                                require(received <= size) { "Update size does not match." }
                                                output.write(buffer, 0, count)
                                                val progress = (received * 100 / size).toInt()
                                                if (progress != lastProgress) {
                                                    lastProgress = progress
                                                    runOnUiThread { channel.invokeMethod("progress", progress) }
                                                }
                                            }
                                        }
                                    }
                                    require(received == size && partial.renameTo(apk)) { "Download was incomplete. Try again." }
                                } finally {
                                    connection.disconnect()
                                    partial.delete()
                                }
                                require(validApk(checksum, size, version)) { "The update could not be verified. Contact your administrator." }
                            }
                            runOnUiThread { downloading = false; result.success(null) }
                        } catch (e: Exception) {
                            apk.delete()
                            runOnUiThread { downloading = false; result.error("DOWNLOAD_FAILED", e.message, null) }
                        }
                    }
                }
                "install" -> {
                    try {
                        require(apk.isFile) { "Download the update again." }
                        if (Build.VERSION.SDK_INT >= 26 && !packageManager.canRequestPackageInstalls()) {
                            startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:$packageName")))
                            result.success(false)
                        } else {
                            val uri = FileProvider.getUriForFile(this, "$packageName.updates", apk)
                            startActivity(Intent(Intent.ACTION_VIEW).apply {
                                setDataAndType(uri, "application/vnd.android.package-archive")
                                addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                            })
                            result.success(true)
                        }
                    } catch (e: Exception) {
                        result.error("INSTALL_FAILED", e.message, null)
                    }
                }
                else -> result.notImplemented()
            }
        }
    }

    /**
     * Opens the manufacturer's autostart / background-run screen for this app.
     * These activities are not public API and move between OS versions, so
     * each brand has a list of known locations tried in order. Returns "oem"
     * when one opened, "app" when it fell back to this app's system settings
     * page (where "Battery" lives on every Android), "none" if even that failed.
     */
    private fun openOemSettings(): String {
        val brand = (Build.MANUFACTURER ?: "").lowercase()
        val candidates: List<ComponentName> = when {
            brand in listOf("xiaomi", "redmi", "poco") -> listOf(
                ComponentName("com.miui.securitycenter", "com.miui.permcenter.autostart.AutoStartManagementActivity"),
            )
            brand in listOf("oppo", "realme", "oneplus") -> listOf(
                ComponentName("com.coloros.safecenter", "com.coloros.safecenter.permission.startup.StartupAppListActivity"),
                ComponentName("com.coloros.safecenter", "com.coloros.safecenter.startupapp.StartupAppListActivity"),
                ComponentName("com.oppo.safe", "com.oppo.safe.permission.startup.StartupAppListActivity"),
                ComponentName("com.oneplus.security", "com.oneplus.security.chainlaunch.view.ChainLaunchAppListActivity"),
            )
            brand in listOf("vivo", "iqoo") -> listOf(
                ComponentName("com.vivo.permissionmanager", "com.vivo.permissionmanager.activity.BgStartUpManagerActivity"),
                ComponentName("com.iqoo.secure", "com.iqoo.secure.ui.phoneoptimize.BgStartUpManager"),
                ComponentName("com.iqoo.secure", "com.iqoo.secure.ui.phoneoptimize.AddWhiteListActivity"),
            )
            brand == "samsung" -> listOf(
                ComponentName("com.samsung.android.lool", "com.samsung.android.sm.ui.battery.BatteryActivity"),
            )
            brand in listOf("huawei", "honor") -> listOf(
                ComponentName("com.huawei.systemmanager", "com.huawei.systemmanager.startupmgr.ui.StartupNormalAppListActivity"),
                ComponentName("com.huawei.systemmanager", "com.huawei.systemmanager.optimize.process.ProtectActivity"),
            )
            else -> emptyList()
        }
        for (component in candidates) {
            try {
                startActivity(Intent().setComponent(component).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
                return "oem"
            } catch (e: Exception) {
                // Not on this ROM version, or not exported here; try the next.
            }
        }
        return try {
            startActivity(
                Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName"))
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
            )
            "app"
        } catch (e: Exception) {
            "none"
        }
    }

    @Suppress("DEPRECATION")
    private fun validApk(checksum: String, size: Long, version: Long): Boolean {
        if (!apk.isFile || apk.length() != size) return false
        val digest = MessageDigest.getInstance("SHA-256")
        apk.inputStream().use { input ->
            val buffer = ByteArray(64 * 1024)
            while (true) {
                val count = input.read(buffer)
                if (count < 0) break
                digest.update(buffer, 0, count)
            }
        }
        if (!digest.digest().joinToString("") { "%02x".format(it) }.equals(checksum, true)) return false
        val info = packageManager.getPackageArchiveInfo(apk.path, 0) ?: return false
        val code = if (Build.VERSION.SDK_INT >= 28) info.longVersionCode else info.versionCode.toLong()
        val installed = packageManager.getPackageInfo(packageName, 0)
        val installedCode = if (Build.VERSION.SDK_INT >= 28) installed.longVersionCode else installed.versionCode.toLong()
        return info.packageName == packageName && code == version && code > installedCode &&
            (Build.VERSION.SDK_INT < 24 || (info.applicationInfo?.minSdkVersion ?: 0) <= Build.VERSION.SDK_INT)
    }
}
