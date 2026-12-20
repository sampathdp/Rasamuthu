package lk.codeplay.rasamuthu_erp_mobile

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** The working-hours alarm, a reboot, or an app update. */
class TrackingReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (!TrackingAlarms.isEnabled(context)) return
        if (TrackingAlarms.inHours(context)) TrackingService.start(context)
        TrackingAlarms.schedule(context)
    }
}
