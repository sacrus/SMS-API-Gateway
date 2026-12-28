package pt.smsapi.gateway.data

import android.content.Context
import android.os.Build
import pt.smsapi.gateway.crypto.SecureStore

object Settings {

    private const val PREFS = "smsapi_settings"

    private const val K_SERVER = "server_url"
    private const val K_DEVICE = "device_name"
    private const val K_INTERVAL = "poll_interval"
    private const val K_MAX = "max_per_poll"
    private const val K_AUTOSTART = "auto_start"
    private const val K_NOTIFY_SENT = "notify_sent"
    private const val K_INSTALL_ID = "install_id"
    private const val K_SUBSCRIPTION_LEGACY = "subscription_id"
    private const val K_SUBSCRIPTIONS = "subscription_ids"
    private const val K_SERVER_DEVICE_ID_PREFIX = "server_device_id_"
    private const val K_LOG_COLLAPSED = "log_collapsed"
    private const val K_LANGUAGE = "ui_language"

    const val K_API_KEY = "api_key"
    private const val K_DEVICE_TOKEN_LEGACY = "device_token"
    private const val K_DEVICE_TOKEN_PREFIX = "device_token_"

    const val MIN_INTERVAL = 15
    const val MAX_INTERVAL = 86_400
    const val DEFAULT_INTERVAL = 60
    const val DEFAULT_MAX_PER_POLL = 5

    private fun prefs(context: Context) =
        context.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    private fun channelKey(subscriptionId: Int): String =
        if (subscriptionId == Sims.AUTO_SUBSCRIPTION_ID) "auto" else "sub_$subscriptionId"

    // ---------------------------------------------------------------- server

    fun serverUrl(context: Context): String = prefs(context).getString(K_SERVER, "") ?: ""

    fun setServerUrl(context: Context, value: String) {
        prefs(context).edit().putString(K_SERVER, value.trim().trimEnd('/')).apply()
    }

    fun deviceName(context: Context): String =
        prefs(context).getString(K_DEVICE, "")?.takeIf { it.isNotBlank() } ?: defaultDeviceName()

    fun setDeviceName(context: Context, value: String) {
        prefs(context).edit().putString(K_DEVICE, value.trim()).apply()
    }

    fun defaultDeviceName(): String {
        val model = Build.MODEL?.trim().orEmpty().ifEmpty { "Android" }
        return "Android - $model"
    }

    /**
     * Device name sent to the server for a given SIM/eSIM channel so multiple
     * SIMs on the same phone appear clearly distinguished in the website panel.
     */
    fun deviceNameFor(baseName: String, subscriptionId: Int, simOptions: List<SimOption>): String {
        val cleanBase = baseName.trim().ifEmpty { defaultDeviceName() }
        if (subscriptionId == Sims.AUTO_SUBSCRIPTION_ID) return cleanBase
        val label = Sims.find(simOptions, subscriptionId)?.shortLabel ?: "SIM #$subscriptionId"
        return if (cleanBase.contains(label, ignoreCase = true)) cleanBase else "$cleanBase ($label)"
    }

    // ---------------------------------------------------------------- tuning

    fun intervalSecs(context: Context): Int =
        prefs(context).getInt(K_INTERVAL, DEFAULT_INTERVAL).coerceIn(MIN_INTERVAL, MAX_INTERVAL)

    fun setIntervalSecs(context: Context, value: Int) {
        prefs(context).edit()
            .putInt(K_INTERVAL, value.coerceIn(MIN_INTERVAL, MAX_INTERVAL))
            .apply()
    }

    fun maxPerPoll(context: Context): Int =
        prefs(context).getInt(K_MAX, DEFAULT_MAX_PER_POLL).coerceIn(1, 100)

    fun setMaxPerPoll(context: Context, value: Int) {
        prefs(context).edit().putInt(K_MAX, value.coerceIn(1, 100)).apply()
    }

    // --------------------------------------------------------- SIM channels

    /**
     * Selected SIM/eSIM subscriptions to register and poll independently.
     * Either `[Sims.AUTO_SUBSCRIPTION_ID]` (single system-default access) or
     * one or more real Android subscription IDs (each gets its own server ID).
     */
    fun selectedSubscriptions(context: Context): List<Int> {
        val p = prefs(context)
        val raw = p.getString(K_SUBSCRIPTIONS, null)
        if (raw == null) {
            // Seamless migration from single-SIM settings
            val legacySub = p.getInt(K_SUBSCRIPTION_LEGACY, Sims.AUTO_SUBSCRIPTION_ID)
            val legacyToken = SecureStore.get(context, K_DEVICE_TOKEN_LEGACY)
            if (!legacyToken.isNullOrBlank() && deviceTokenFor(context, legacySub).isNullOrBlank()) {
                setDeviceTokenFor(context, legacySub, legacyToken)
            }
            val initial = listOf(legacySub)
            setSelectedSubscriptions(context, initial)
            return initial
        }

        val parsed = raw.split(',')
            .mapNotNull { it.trim().toIntOrNull() }
            .distinct()

        return when {
            parsed.isEmpty() -> listOf(Sims.AUTO_SUBSCRIPTION_ID)
            parsed.contains(Sims.AUTO_SUBSCRIPTION_ID) && parsed.size > 1 ->
                parsed.filter { it != Sims.AUTO_SUBSCRIPTION_ID }
            else -> parsed
        }
    }

    fun setSelectedSubscriptions(context: Context, subscriptionIds: Collection<Int>) {
        val cleaned = subscriptionIds.distinct().let { list ->
            when {
                list.isEmpty() -> listOf(Sims.AUTO_SUBSCRIPTION_ID)
                list.size > 1 && list.contains(Sims.AUTO_SUBSCRIPTION_ID) ->
                    list.filter { it != Sims.AUTO_SUBSCRIPTION_ID }
                else -> list
            }
        }
        prefs(context).edit()
            .putString(K_SUBSCRIPTIONS, cleaned.joinToString(","))
            .apply()
    }

    fun autoStart(context: Context): Boolean = prefs(context).getBoolean(K_AUTOSTART, true)

    fun setAutoStart(context: Context, value: Boolean) {
        prefs(context).edit().putBoolean(K_AUTOSTART, value).apply()
    }

    fun notifySent(context: Context): Boolean = prefs(context).getBoolean(K_NOTIFY_SENT, false)

    fun setNotifySent(context: Context, value: Boolean) {
        prefs(context).edit().putBoolean(K_NOTIFY_SENT, value).apply()
    }

    fun logCollapsed(context: Context): Boolean = prefs(context).getBoolean(K_LOG_COLLAPSED, false)

    fun setLogCollapsed(context: Context, value: Boolean) {
        prefs(context).edit().putBoolean(K_LOG_COLLAPSED, value).apply()
    }

    /**
     * UI language as a BCP-47 tag. An empty string means "follow the phone's
     * language" (falling back to English if unsupported).
     */
    fun language(context: Context): String = prefs(context).getString(K_LANGUAGE, "") ?: ""

    fun setLanguage(context: Context, value: String) {
        prefs(context).edit().putString(K_LANGUAGE, value.trim()).apply()
    }

    /** Base random identifier for this app installation. */
    fun installId(context: Context): String {
        prefs(context).getString(K_INSTALL_ID, null)?.let { return it }
        val generated = java.util.UUID.randomUUID().toString().replace("-", "")
        prefs(context).edit().putString(K_INSTALL_ID, generated).apply()
        return generated
    }

    /**
     * Per-channel install_id sent to `/register` so each SIM/eSIM card gets its
     * own separate `device_id` on the website while still re-linking deterministically
     * if re-registered later.
     */
    fun installIdFor(context: Context, subscriptionId: Int): String {
        val base = installId(context)
        return if (subscriptionId == Sims.AUTO_SUBSCRIPTION_ID) base else "$base:sub:$subscriptionId"
    }

    fun serverDeviceIdFor(context: Context, subscriptionId: Int): Int =
        prefs(context).getInt(K_SERVER_DEVICE_ID_PREFIX + channelKey(subscriptionId), 0)

    fun setServerDeviceIdFor(context: Context, subscriptionId: Int, deviceId: Int) {
        if (deviceId <= 0) return
        prefs(context).edit()
            .putInt(K_SERVER_DEVICE_ID_PREFIX + channelKey(subscriptionId), deviceId)
            .apply()
    }

    // --------------------------------------------------------------- secrets

    fun apiKey(context: Context): String? = SecureStore.get(context, K_API_KEY)

    fun setApiKey(context: Context, value: String) = SecureStore.put(context, K_API_KEY, value.trim())

    fun deviceTokenFor(context: Context, subscriptionId: Int): String? {
        val token = SecureStore.get(context, K_DEVICE_TOKEN_PREFIX + channelKey(subscriptionId))
        if (!token.isNullOrBlank()) return token
        if (subscriptionId == Sims.AUTO_SUBSCRIPTION_ID) {
            return SecureStore.get(context, K_DEVICE_TOKEN_LEGACY)
        }
        return null
    }

    fun setDeviceTokenFor(context: Context, subscriptionId: Int, value: String) {
        SecureStore.put(context, K_DEVICE_TOKEN_PREFIX + channelKey(subscriptionId), value.trim())
    }

    fun clearDeviceTokenFor(context: Context, subscriptionId: Int) {
        SecureStore.remove(context, K_DEVICE_TOKEN_PREFIX + channelKey(subscriptionId))
        if (subscriptionId == Sims.AUTO_SUBSCRIPTION_ID) {
            SecureStore.remove(context, K_DEVICE_TOKEN_LEGACY)
        }
        prefs(context).edit()
            .remove(K_SERVER_DEVICE_ID_PREFIX + channelKey(subscriptionId))
            .apply()
    }

    fun clearAllDeviceTokens(context: Context) {
        SecureStore.removeByPrefix(context, K_DEVICE_TOKEN_PREFIX)
        SecureStore.remove(context, K_DEVICE_TOKEN_LEGACY)
        val p = prefs(context)
        val idKeys = p.all.keys.filter { it.startsWith(K_SERVER_DEVICE_ID_PREFIX) }
        if (idKeys.isNotEmpty()) {
            val editor = p.edit()
            idKeys.forEach { editor.remove(it) }
            editor.apply()
        }
    }

    fun hasAnyDeviceToken(context: Context): Boolean =
        selectedSubscriptions(context).any { !deviceTokenFor(context, it).isNullOrBlank() }

    // ----------------------------------------------------------------- state

    fun isConfigured(context: Context): Boolean =
        serverUrl(context).isNotBlank() && !apiKey(context).isNullOrBlank()
}
