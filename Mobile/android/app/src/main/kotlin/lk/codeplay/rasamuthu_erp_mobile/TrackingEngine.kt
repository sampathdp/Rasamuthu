package lk.codeplay.rasamuthu_erp_mobile

import android.content.Context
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
                else -> result.notImplemented()
            }
        }
        engine = created
        created.dartExecutor.executeDartEntrypoint(DartExecutor.DartEntrypoint.createDefault())
        return created
    }
}
