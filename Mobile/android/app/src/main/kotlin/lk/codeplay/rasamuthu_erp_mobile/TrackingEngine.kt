package lk.codeplay.rasamuthu_erp_mobile

import android.app.AlarmManager
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.PowerManager
import android.provider.Settings
import android.util.Log
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.embedding.engine.dart.DartExecutor
import io.flutter.plugin.common.MethodChannel

/**
 * The one Flutter engine of the process. It runs the app with or without a screen, so tracking
 * can start from an alarm or after a reboot. Must be used on the main thread.
 */
object TrackingEngine {
    private var engine: FlutterEngine? = null

    fun get(context: Context): FlutterEngine {
        engine?.let { return it }
        val app = context.applicationContext
        val created = FlutterEngine(app)
        MethodChannel(created.dartExecutor.binaryMessenger, "rasamuthu/tracking_host").setMethodCallHandler { call, result ->
            when (call.method) {
                "setSchedule" -> {
                    TrackingAlarms.save(app, call.argument<Int>("startMinute")!!, call.argument<Int>("endMinute")!!)
                    result.success(null)
                }
                "start" -> {
                    TrackingService.start(app, call.argument<String>("text"))
                    result.success(null)
                }
                "stop" -> {
                    TrackingService.stop(app)
                    result.success(null)
                }
                "disable" -> {
                    TrackingAlarms.disable(app)
                    TrackingService.stop(app)
                    result.success(null)
                }
                "canStartByItself" -> result.success(canStartByItself(app))
                "openBatterySettings" -> {
                    openBatterySettings(app)
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        }
        engine = created
        created.dartExecutor.executeDartEntrypoint(DartExecutor.DartEntrypoint.createDefault())
        return created
    }

    private fun batteryUnrestricted(app: Context) = Build.VERSION.SDK_INT < 23 ||
        (app.getSystemService(Context.POWER_SERVICE) as PowerManager).isIgnoringBatteryOptimizations(app.packageName)

    /** Android 12+ refuses a start from a closed app unless one of these is allowed. */
    private fun canStartByItself(app: Context) = Build.VERSION.SDK_INT < 31 ||
        (app.getSystemService(Context.ALARM_SERVICE) as AlarmManager).canScheduleExactAlarms() ||
        batteryUnrestricted(app)

    /** The system list, where the user picks the app. Needs no permission, unlike the direct prompt. */
    private fun openBatterySettings(app: Context) {
        if (Build.VERSION.SDK_INT < 23 || batteryUnrestricted(app)) return
        try {
            app.startActivity(
                Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
            )
        } catch (e: ActivityNotFoundException) {
            Log.w("TrackingEngine", "No battery settings screen", e)
        }
    }
}
