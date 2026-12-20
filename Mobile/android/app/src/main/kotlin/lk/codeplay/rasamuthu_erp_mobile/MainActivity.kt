package lk.codeplay.rasamuthu_erp_mobile

import android.content.Context
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine

class MainActivity : FlutterActivity() {
    // The screen and the tracking service share one Dart app, so there is only one tracker.
    override fun provideFlutterEngine(context: Context): FlutterEngine = TrackingEngine.get(context)
}
