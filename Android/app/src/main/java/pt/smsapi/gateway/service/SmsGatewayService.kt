package pt.smsapi.gateway.service

import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.withTimeoutOrNull
import pt.smsapi.gateway.R
import pt.smsapi.gateway.data.Level
import pt.smsapi.gateway.data.LocalDb
import pt.smsapi.gateway.data.Settings
import pt.smsapi.gateway.data.Sims
import pt.smsapi.gateway.net.ApiClient
import pt.smsapi.gateway.net.ApiException
import pt.smsapi.gateway.net.QueuedSms
import pt.smsapi.gateway.sms.SmsResult
import pt.smsapi.gateway.sms.SmsSender
import java.util.concurrent.atomic.AtomicBoolean

class SmsGatewayService : Service() {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val cycleLock = Mutex()
    private val forceRegisterNext = AtomicBoolean(false)
    private val sender by lazy { SmsSender(this) }

    private var loopJob: Job? = null
    private var wakeLock: PowerManager.WakeLock? = null
    private lateinit var db: LocalDb

    override fun onCreate() {
        super.onCreate()
        db = LocalDb(this)
        Notifications.ensureChannels(this)
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == ACTION_STOP) {
            stopEverything()
            return START_NOT_STICKY
        }

        if (intent?.action == ACTION_FORCE_REGISTER) {
            forceRegisterNext.set(true)
        }

        startForegroundWith(getString(R.string.notif_text_ready))
        GatewayState.update { it.copy(running = true, phase = GatewayState.Phase.STARTING) }

        if (loopJob?.isActive != true) {
            loopJob = scope.launch { loop() }
        } else if (intent?.action == ACTION_POLL_NOW || intent?.action == ACTION_FORCE_REGISTER) {
            scope.launch { runCycle() }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        loopJob?.cancel()
        wakeLock?.let { if (it.isHeld) it.release() }
        wakeLock = null
        GatewayState.update { GatewayState.Status() }
        scope.cancel()
        super.onDestroy()
    }

    // ------------------------------------------------------------------- loop

    private suspend fun loop() {
        while (currentCoroutineContext().isActive) {
            runCycle()

            val waitMs = Settings.intervalSecs(this@SmsGatewayService).toLong() * 1000L
            GatewayState.update { it.copy(nextPollAt = System.currentTimeMillis() + waitMs) }
            delay(waitMs)
        }
    }

    private suspend fun runCycle() {
        if (!cycleLock.tryLock()) return

        try {
            acquireWakeLock()

            val server = Settings.serverUrl(this)
            val apiKey = Settings.apiKey(this)

            if (server.isBlank() || apiKey.isNullOrBlank()) {
                GatewayState.setError(getString(R.string.msg_no_server_configured))
                return
            }
            if (!hasInternet()) {
                GatewayState.setError(getString(R.string.msg_no_internet))
                return
            }

            val forceRegister = forceRegisterNext.getAndSet(false)
            val simOptions = Sims.active(this)
            val hasSimPerm = Sims.hasPermission(this)
            val subscriptions = Settings.selectedSubscriptions(this)
            val baseDeviceName = Settings.deviceName(this)

            val channelStatuses = ArrayList<GatewayState.ChannelInfo>(subscriptions.size)
            var totalPending = 0
            var totalAckedThisCycle = 0
            var anyRegistered = false
            val errors = ArrayList<String>()

            GatewayState.setPhase(GatewayState.Phase.POLLING)

            for (subscriptionId in subscriptions) {
                val simOption = Sims.find(simOptions, subscriptionId)
                val simLabel = Sims.labelFor(this, simOptions, subscriptionId)

                // If a specific SIM/eSIM card was selected, ensure it is currently active
                // before claiming messages meant for that card.
                if (subscriptionId != Sims.AUTO_SUBSCRIPTION_ID && hasSimPerm && simOption == null) {
                    val msg = getString(R.string.sim_inactive_skipped, simLabel)
                    errors += msg
                    channelStatuses += GatewayState.ChannelInfo(
                        subscriptionId = subscriptionId,
                        label = simLabel,
                        serverDeviceId = Settings.serverDeviceIdFor(this, subscriptionId),
                        pending = 0,
                        error = msg
                    )
                    continue
                }

                try {
                    var token = Settings.deviceTokenFor(this, subscriptionId)
                    if (forceRegister || token.isNullOrBlank()) {
                        val response = ApiClient(server, apiKey, null).register(
                            deviceName = Settings.deviceNameFor(baseDeviceName, subscriptionId, simOptions),
                            installId = Settings.installIdFor(this, subscriptionId),
                            manufacturer = Build.MANUFACTURER ?: "Android",
                            model = Build.MODEL ?: "device",
                            osVersion = Build.VERSION.RELEASE ?: "?",
                            simLabel = simLabel
                        )
                        token = response.getString("device_token")
                        val serverId = response.optInt("device_id", 0)
                        Settings.setDeviceTokenFor(this, subscriptionId, token)
                        Settings.setServerDeviceIdFor(this, subscriptionId, serverId)
                        applyServerOverrides(response)
                        db.add(
                            Level.INFO,
                            if (serverId > 0) getString(R.string.log_registered_channel, simLabel, serverId)
                            else getString(R.string.log_registered)
                        )
                    }

                    anyRegistered = true
                    val client = ApiClient(server, apiKey, token)

                    val heartbeat = client.heartbeat(simLabel)
                    applyServerOverrides(heartbeat)
                    val serverId = heartbeat.optInt("device_id", Settings.serverDeviceIdFor(this, subscriptionId))
                    if (serverId > 0) {
                        Settings.setServerDeviceIdFor(this, subscriptionId, serverId)
                    }
                    val pendingBefore = heartbeat.optInt("pending", 0)

                    val queue = client.poll(Settings.maxPerPoll(this))
                    val acknowledged = ArrayList<Long>(queue.size)

                    for (message in queue) {
                        GatewayState.setPhase(GatewayState.Phase.SENDING)
                        val result = dispatch(message, subscriptionId)
                        val ackId = handleResult(client, message, result, simLabel)
                        if (ackId > 0L) acknowledged += ackId
                    }
                    if (acknowledged.isNotEmpty()) {
                        client.ack(acknowledged)
                    }

                    val remaining = (pendingBefore - queue.size).coerceAtLeast(0)
                    totalPending += remaining
                    totalAckedThisCycle += acknowledged.size

                    channelStatuses += GatewayState.ChannelInfo(
                        subscriptionId = subscriptionId,
                        label = simLabel,
                        serverDeviceId = serverId,
                        pending = remaining,
                        error = null
                    )
                } catch (e: ApiException) {
                    if (e.code == "device_revoked" || e.code == "device_not_found") {
                        Settings.clearDeviceTokenFor(this, subscriptionId)
                        db.add(Level.WARN, "$simLabel: ${getString(R.string.log_token_rejected)}")
                    }
                    val errText = "$simLabel — ${e.code}: ${e.message}"
                    errors += errText
                    db.add(Level.ERROR, "API $errText")
                    channelStatuses += GatewayState.ChannelInfo(
                        subscriptionId = subscriptionId,
                        label = simLabel,
                        serverDeviceId = Settings.serverDeviceIdFor(this, subscriptionId),
                        pending = 0,
                        error = "${e.code}: ${e.message}"
                    )
                } catch (e: Exception) {
                    val reason = e.message ?: e.javaClass.simpleName
                    val errText = "$simLabel — $reason"
                    errors += errText
                    db.add(Level.ERROR, errText)
                    channelStatuses += GatewayState.ChannelInfo(
                        subscriptionId = subscriptionId,
                        label = simLabel,
                        serverDeviceId = Settings.serverDeviceIdFor(this, subscriptionId),
                        pending = 0,
                        error = reason
                    )
                }
            }

            val combinedError = errors.takeIf { it.isNotEmpty() }?.joinToString("\n")
            val finalPhase = if (combinedError != null && !anyRegistered) {
                GatewayState.Phase.ERROR
            } else if (combinedError != null && channelStatuses.all { it.error != null }) {
                GatewayState.Phase.ERROR
            } else {
                GatewayState.Phase.OK
            }

            GatewayState.update {
                it.copy(
                    phase = finalPhase,
                    lastPollAt = System.currentTimeMillis(),
                    lastError = combinedError,
                    pending = totalPending,
                    sentThisCycle = totalAckedThisCycle,
                    totalSent = it.totalSent + totalAckedThisCycle,
                    registered = anyRegistered,
                    channels = channelStatuses
                )
            }
            updateNotification(getString(R.string.notif_text_ready))
        } finally {
            wakeLock?.let { if (it.isHeld) it.release() }
            cycleLock.unlock()
        }
    }

    /**
     * The administrator can pin the polling interval and batch size from the web
     * panel; a value of 0 means "keep whatever the app is configured with".
     */
    private fun applyServerOverrides(response: org.json.JSONObject) {
        val interval = response.optInt("poll_interval", 0)
        if (interval in Settings.MIN_INTERVAL..Settings.MAX_INTERVAL) {
            Settings.setIntervalSecs(this, interval)
        }
        val maxPerPoll = response.optInt("max_per_poll", 0)
        if (maxPerPoll in 1..100) {
            Settings.setMaxPerPoll(this, maxPerPoll)
        }
    }

    private suspend fun dispatch(message: QueuedSms, subscriptionId: Int): SmsResult? =
        withTimeoutOrNull(SEND_TIMEOUT_MS) { sender.send(message.phone, message.body, subscriptionId) }

    private suspend fun handleResult(
        client: ApiClient,
        message: QueuedSms,
        result: SmsResult?,
        simLabel: String
    ): Long {
        if (result == null) {
            val reason = getString(R.string.log_send_timeout)
            runCatching { client.fail(message.id, reason) }
            db.add(Level.ERROR, reason, message.phone, message.body, message.id)
            Notifications.alert(this, getString(R.string.notif_title), reason)
            return 0L
        }

        if (result.ok) {
            db.add(
                Level.SEND,
                getString(R.string.log_send_ok, result.parts, simLabel),
                message.phone,
                message.body,
                message.id
            )
            if (Settings.notifySent(this)) {
                Notifications.alert(
                    this,
                    getString(R.string.notif_sent, message.phone),
                    "${getString(R.string.log_sim_used, simLabel)} · ${getString(R.string.log_parts, result.parts)}\n${message.body}"
                )
            }
            return message.id
        }

        val reason = result.error ?: getString(R.string.log_send_failed_unknown)
        runCatching { client.fail(message.id, reason) }
        db.add(Level.ERROR, reason, message.phone, message.body, message.id)
        Notifications.alert(this, getString(R.string.notif_failed, message.phone), reason)
        return 0L
    }

    // ------------------------------------------------------------------ infra

    private fun stopEverything() {
        loopJob?.cancel()
        stopForeground(STOP_FOREGROUND_REMOVE)
        GatewayState.update { GatewayState.Status() }
        stopSelf()
    }

    private fun startForegroundWith(text: String) {
        val notification = Notifications.status(this, text)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(
                Notifications.NOTIF_STATUS_ID,
                notification,
                ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE
            )
        } else {
            startForeground(Notifications.NOTIF_STATUS_ID, notification)
        }
    }

    private fun updateNotification(text: String) {
        val manager = getSystemService(android.app.NotificationManager::class.java) ?: return
        runCatching {
            manager.notify(
                Notifications.NOTIF_STATUS_ID,
                Notifications.status(this, text)
            )
        }
    }

    private fun hasInternet(): Boolean {
        val manager = getSystemService(ConnectivityManager::class.java) ?: return true
        val network = manager.activeNetwork ?: return false
        val capabilities = manager.getNetworkCapabilities(network) ?: return false
        return capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
    }

    @Suppress("DEPRECATION")
    private fun acquireWakeLock() {
        if (wakeLock?.isHeld == true) return
        val power = getSystemService(PowerManager::class.java) ?: return
        wakeLock = try {
            power.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, WAKE_LOCK_TAG).apply {
                setReferenceCounted(false)
                acquire(WAKE_LOCK_MS)
            }
        } catch (e: Exception) {
            null
        }
    }

    fun isIgnoringBatteryOptimisations(): Boolean {
        val power = getSystemService(PowerManager::class.java) ?: return true
        return power.isIgnoringBatteryOptimizations(packageName)
    }

    companion object {
        const val ACTION_STOP = "pt.smsapi.gateway.action.STOP"
        const val ACTION_POLL_NOW = "pt.smsapi.gateway.action.POLL_NOW"
        const val ACTION_FORCE_REGISTER = "pt.smsapi.gateway.action.FORCE_REGISTER"

        private const val SEND_TIMEOUT_MS = 90_000L
        private const val WAKE_LOCK_MS = 120_000L
        private const val WAKE_LOCK_TAG = "smsapi:gateway:cycle"

        fun start(context: Context) {
            ContextCompat.startForegroundService(
                context,
                Intent(context, SmsGatewayService::class.java)
            )
        }

        fun registerAndStart(context: Context) {
            ContextCompat.startForegroundService(
                context,
                Intent(context, SmsGatewayService::class.java).setAction(ACTION_FORCE_REGISTER)
            )
        }

        fun stop(context: Context) {
            context.startService(
                Intent(context, SmsGatewayService::class.java).setAction(ACTION_STOP)
            )
        }

        fun syncNow(context: Context) {
            context.startService(
                Intent(context, SmsGatewayService::class.java).setAction(ACTION_POLL_NOW)
            )
        }

        @Suppress("unused")
        fun batterySettingsIntent(): Intent =
            Intent(android.provider.Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)
    }
}
