package lk.codeplay.rasamuthu_erp_mobile

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import java.util.Calendar
import java.util.TimeZone

/**
 * Wakes the app at the start of working hours, and every 15 minutes inside them in case Android
 * closed it. Times are business time (Asia/Colombo, UTC+05:30). Days off are decided in Dart.
 */
object TrackingAlarms {
    private const val PREFS = "tracking_host"
    private const val WATCHDOG_MILLIS = 15 * 60_000L

    private fun prefs(context: Context) = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    fun isEnabled(context: Context) = prefs(context).getBoolean("enabled", false)

    fun save(context: Context, startMinute: Int, endMinute: Int) {
        prefs(context).edit().putBoolean("enabled", true).putInt("start", startMinute).putInt("end", endMinute).apply()
        schedule(context)
    }

    fun disable(context: Context) {
        prefs(context).edit().putBoolean("enabled", false).apply()
        (context.getSystemService(Context.ALARM_SERVICE) as AlarmManager).cancel(alarm(context))
    }

    private fun now() = Calendar.getInstance(TimeZone.getTimeZone("GMT+05:30"))

    private fun minuteOfDay(time: Calendar) = time.get(Calendar.HOUR_OF_DAY) * 60 + time.get(Calendar.MINUTE)

    fun inHours(context: Context): Boolean {
        val p = prefs(context)
        return minuteOfDay(now()) in p.getInt("start", 450) until p.getInt("end", 1230)
    }

    fun millisUntilEnd(context: Context): Long {
        val minutes = prefs(context).getInt("end", 1230) - minuteOfDay(now())
        return if (minutes > 0) minutes * 60_000L else WATCHDOG_MILLIS
    }

    fun schedule(context: Context) {
        if (!isEnabled(context)) return
        val start = prefs(context).getInt("start", 450)
        val at = now()
        if (inHours(context)) {
            at.timeInMillis += WATCHDOG_MILLIS
        } else {
            if (minuteOfDay(at) >= start) at.add(Calendar.DAY_OF_MONTH, 1)
            at.set(Calendar.HOUR_OF_DAY, start / 60)
            at.set(Calendar.MINUTE, start % 60)
            at.set(Calendar.SECOND, 0)
            at.set(Calendar.MILLISECOND, 0)
        }
        val manager = context.getSystemService(Context.ALARM_SERVICE) as AlarmManager
        if (Build.VERSION.SDK_INT < 31 || manager.canScheduleExactAlarms()) {
            manager.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at.timeInMillis, alarm(context))
        } else {
            manager.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at.timeInMillis, alarm(context))
        }
    }

    private fun alarm(context: Context): PendingIntent = PendingIntent.getBroadcast(
        context,
        0,
        Intent(context, TrackingReceiver::class.java),
        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
    )
}
