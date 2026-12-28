package pt.smsapi.gateway.ui

import android.Manifest
import android.app.role.RoleManager
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.res.ColorStateList
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.view.View
import android.view.animation.DecelerateInterpolator
import android.widget.LinearLayout
import android.widget.Toast
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import androidx.recyclerview.widget.LinearLayoutManager
import com.google.android.material.checkbox.MaterialCheckBox
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import pt.smsapi.gateway.R
import pt.smsapi.gateway.data.Level
import pt.smsapi.gateway.data.LocalDb
import pt.smsapi.gateway.data.Settings
import pt.smsapi.gateway.data.SimOption
import pt.smsapi.gateway.data.Sims
import pt.smsapi.gateway.data.UiLanguage
import pt.smsapi.gateway.databinding.ActivityMainBinding
import pt.smsapi.gateway.net.ApiClient
import pt.smsapi.gateway.service.GatewayState
import pt.smsapi.gateway.service.SmsGatewayService
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

class MainActivity : AppCompatActivity() {

    private lateinit var binding: ActivityMainBinding
    private lateinit var db: LocalDb
    private val adapter = LogAdapter()
    private val clock = SimpleDateFormat("dd/MM HH:mm:ss", Locale.getDefault())

    private var simOptions: List<SimOption> = emptyList()
    private val draftSelectedSubs = linkedSetOf<Int>()
    private var pendingLanguage: String = ""

    private var splashDone = false
    private var welcomeDone = false
    private var splashJob: Job? = null

    private enum class PermAction { GRANT, PHONE, BATTERY, SMS_ROLE, NONE }

    private val permissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestMultiplePermissions()
    ) {
        refreshSims()
        updatePermissionCard()
    }

    private val roleLauncher = registerForActivityResult(
        ActivityResultContracts.StartActivityForResult()
    ) { updatePermissionCard() }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        binding = ActivityMainBinding.inflate(layoutInflater)
        setContentView(binding.root)

        db = LocalDb(this)

        draftSelectedSubs.clear()
        draftSelectedSubs.addAll(Settings.selectedSubscriptions(this))

        binding.listLog.layoutManager = LinearLayoutManager(this)
        binding.listLog.adapter = adapter
        binding.listLog.itemAnimator = null

        binding.btnSaveRegister.setOnClickListener { persist(register = true) }
        binding.btnSaveOnly.setOnClickListener { persist(register = false) }
        binding.btnCloseSettings.setOnClickListener { showSetup(false) }
        binding.btnToggleService.setOnClickListener { toggleService() }
        binding.btnSync.setOnClickListener { SmsGatewayService.syncNow(this) }
        binding.btnPing.setOnClickListener { ping() }
        binding.btnSettings.setOnClickListener {
            loadConfigIntoForm()
            refreshSims()
            showSetup(true)
        }
        binding.btnRevoke.setOnClickListener { confirmRevoke() }
        binding.btnClearLog.setOnClickListener { confirmClearLog() }
        binding.btnPermAction.setOnClickListener { onPermAction() }
        binding.btnGrantSimPerm.setOnClickListener {
            permissionLauncher.launch(arrayOf(Manifest.permission.READ_PHONE_STATE))
        }
        binding.valChannels.setOnLongClickListener { copyTokens(); true }
        binding.logHeader.setOnClickListener { toggleLog() }
        binding.btnWelcomeContinue.setOnClickListener { finishWelcome() }

        loadConfigIntoForm()
        setupLanguagePicker()
        refreshSims()
        applyLogCollapsed(Settings.logCollapsed(this), save = false)
        showSetup(!Settings.isConfigured(this))
        refreshLog()

        val configured = Settings.isConfigured(this)
        splashDone = savedInstanceState?.getBoolean(STATE_SPLASH_DONE, false) ?: configured
        welcomeDone = savedInstanceState?.getBoolean(STATE_WELCOME_DONE, false) ?: configured

        if (!configured && !welcomeDone) {
            startOnboardingFlow(skipSplash = splashDone)
        } else {
            binding.panelSplash.visibility = View.GONE
            binding.panelWelcome.visibility = View.GONE
            requestMissingPermissions()
        }

        lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                launch { GatewayState.status.collect { render(it) } }
                launch { LocalDb.changes.collect { refreshLog() } }
                launch {
                    while (isActive) {
                        render(GatewayState.status.value)
                        delay(1_000)
                    }
                }
            }
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putBoolean(STATE_SPLASH_DONE, splashDone)
        outState.putBoolean(STATE_WELCOME_DONE, welcomeDone)
    }

    override fun onResume() {
        super.onResume()
        refreshSims()
        if (welcomeDone || Settings.isConfigured(this)) {
            updatePermissionCard()
        }
        refreshLog()
    }

    // ------------------------------------------------------------- onboarding

    private fun startOnboardingFlow(skipSplash: Boolean) {
        if (skipSplash) {
            binding.panelSplash.visibility = View.GONE
            binding.panelWelcome.visibility = View.VISIBLE
            return
        }

        binding.panelWelcome.visibility = View.GONE
        binding.panelSplash.alpha = 1f
        binding.panelSplash.visibility = View.VISIBLE

        binding.imgSplashLogo.scaleX = 0.82f
        binding.imgSplashLogo.scaleY = 0.82f
        binding.imgSplashLogo.alpha = 0f
        binding.imgSplashLogo.animate()
            .alpha(1f)
            .scaleX(1f)
            .scaleY(1f)
            .setDuration(650L)
            .setInterpolator(DecelerateInterpolator())
            .start()

        splashJob?.cancel()
        splashJob = lifecycleScope.launch {
            delay(SPLASH_DURATION_MS)
            splashDone = true
            binding.panelWelcome.alpha = 0f
            binding.panelWelcome.visibility = View.VISIBLE
            binding.panelWelcome.animate().alpha(1f).setDuration(350L).start()
            binding.panelSplash.animate()
                .alpha(0f)
                .setDuration(350L)
                .withEndAction { binding.panelSplash.visibility = View.GONE }
                .start()
        }
    }

    private fun finishWelcome() {
        splashJob?.cancel()
        splashDone = true
        welcomeDone = true
        binding.panelSplash.visibility = View.GONE
        binding.panelWelcome.animate()
            .alpha(0f)
            .setDuration(220L)
            .withEndAction {
                binding.panelWelcome.visibility = View.GONE
                binding.panelWelcome.alpha = 1f
                showSetup(true)
                requestInitialPermissions()
                updatePermissionCard()
            }
            .start()
    }

    // ------------------------------------------------------------------ setup

    private fun loadConfigIntoForm() {
        binding.inputServerUrl.setText(Settings.serverUrl(this))
        binding.inputApiKey.setText(Settings.apiKey(this).orEmpty())
        binding.inputDeviceName.setText(Settings.deviceName(this))
        binding.inputInterval.setText(Settings.intervalSecs(this).toString())
        binding.inputMaxPerPoll.setText(Settings.maxPerPoll(this).toString())
        binding.switchAutoStart.isChecked = Settings.autoStart(this)
        binding.switchNotifySent.isChecked = Settings.notifySent(this)
        draftSelectedSubs.clear()
        draftSelectedSubs.addAll(Settings.selectedSubscriptions(this))
    }

    private fun showSetup(visible: Boolean) {
        val configured = Settings.isConfigured(this)
        binding.txtSetupTitle.setText(if (configured) R.string.action_settings else R.string.setup_title)
        binding.btnCloseSettings.visibility = if (configured) View.VISIBLE else View.GONE
        binding.cardSetup.visibility = if (visible) View.VISIBLE else View.GONE
    }

    private fun persist(register: Boolean) {
        val url = binding.inputServerUrl.text?.toString()?.trim().orEmpty()
        val typedKey = binding.inputApiKey.text?.toString()?.trim().orEmpty()
        val apiKey = typedKey.ifBlank { Settings.apiKey(this).orEmpty() }
        val name = binding.inputDeviceName.text?.toString()?.trim().orEmpty()
            .ifBlank { Settings.defaultDeviceName() }
        val interval = binding.inputInterval.text?.toString()?.toIntOrNull() ?: Settings.DEFAULT_INTERVAL
        val maxPerPoll = binding.inputMaxPerPoll.text?.toString()?.toIntOrNull() ?: Settings.DEFAULT_MAX_PER_POLL

        if (!url.startsWith("http://") && !url.startsWith("https://")) {
            toast(getString(R.string.msg_invalid_url))
            return
        }
        if (apiKey.isBlank()) {
            toast(getString(R.string.msg_invalid_key))
            return
        }
        if (interval < Settings.MIN_INTERVAL) {
            toast(getString(R.string.msg_invalid_interval))
            return
        }
        if (draftSelectedSubs.isEmpty()) {
            toast(getString(R.string.msg_select_at_least_one_sim))
            return
        }

        if (url.startsWith("http://") && !isLocalHost(url)) {
            MaterialAlertDialogBuilder(this)
                .setTitle(R.string.setup_title)
                .setMessage(R.string.warn_insecure_url)
                .setPositiveButton(R.string.action_confirm) { _, _ ->
                    applySettings(url, apiKey, name, interval, maxPerPoll, register)
                }
                .setNegativeButton(R.string.action_cancel, null)
                .show()
            return
        }

        applySettings(url, apiKey, name, interval, maxPerPoll, register)
    }

    private fun applySettings(
        url: String,
        apiKey: String,
        name: String,
        interval: Int,
        maxPerPoll: Int,
        register: Boolean
    ) {
        val normalizedUrl = url.trim().trimEnd('/')
        val serverOrKeyChanged =
            (Settings.serverUrl(this).isNotBlank() && Settings.serverUrl(this) != normalizedUrl) ||
                (!Settings.apiKey(this).isNullOrBlank() && Settings.apiKey(this) != apiKey.trim())

        Settings.setServerUrl(this, normalizedUrl)
        Settings.setApiKey(this, apiKey)
        Settings.setDeviceName(this, name)
        Settings.setIntervalSecs(this, interval)
        Settings.setMaxPerPoll(this, maxPerPoll)
        Settings.setSelectedSubscriptions(this, draftSelectedSubs)
        Settings.setAutoStart(this, binding.switchAutoStart.isChecked)
        Settings.setNotifySent(this, binding.switchNotifySent.isChecked)

        if (serverOrKeyChanged) {
            Settings.clearAllDeviceTokens(this)
        }

        val languageChanged = commitLanguage()

        showSetup(false)
        toast(getString(R.string.msg_settings_saved))

        if (register) {
            SmsGatewayService.registerAndStart(this)
            toast(getString(R.string.msg_registered))
        } else if (GatewayState.status.value.running) {
            SmsGatewayService.syncNow(this)
        }

        if (languageChanged) {
            recreate()
            return
        }

        render(GatewayState.status.value)
    }

    private fun isLocalHost(url: String): Boolean {
        val host = url.removePrefix("http://").removePrefix("https://")
            .substringBefore('/').substringBefore(':').lowercase(Locale.ROOT)
        return host == "localhost" || host == "127.0.0.1" || host == "::1" ||
            host.startsWith("192.168.") || host.startsWith("10.") || host.startsWith("172.")
    }

    // ----------------------------------------------------------------- status

    private fun render(status: GatewayState.Status) {
        binding.valServer.text = Settings.serverUrl(this).ifBlank { getString(R.string.value_none) }
        binding.valDevice.text = Settings.deviceName(this)
        binding.valChannels.text = formatChannelsSummary()
        binding.valLastPoll.text = if (status.lastPollAt > 0) clock.format(Date(status.lastPollAt))
        else getString(R.string.value_none)
        binding.valPending.text = status.pending.toString()

        binding.valNextPoll.text = when {
            !status.running -> getString(R.string.value_none)
            status.nextPollAt <= 0L -> getString(R.string.value_none)
            else -> {
                val seconds = ((status.nextPollAt - System.currentTimeMillis()) / 1000L).coerceAtLeast(0)
                if (seconds < 60) "${seconds}s" else "${seconds / 60}m ${seconds % 60}s"
            }
        }

        val (label, colour) = when (status.phase) {
            GatewayState.Phase.DISABLED -> R.string.state_disabled to R.color.state_idle
            GatewayState.Phase.STARTING -> R.string.state_starting to R.color.state_idle
            GatewayState.Phase.IDLE -> R.string.state_idle to R.color.state_idle
            GatewayState.Phase.POLLING -> R.string.state_polling to R.color.lvl_info
            GatewayState.Phase.SENDING -> R.string.state_sending to R.color.lvl_info
            GatewayState.Phase.OK -> R.string.state_ok to R.color.state_ok
            GatewayState.Phase.ERROR -> R.string.state_error to R.color.state_error
        }
        binding.txtBadge.setText(label)
        binding.txtBadge.backgroundTintList =
            ColorStateList.valueOf(ContextCompat.getColor(this, colour))

        binding.valError.apply {
            val error = status.lastError
            text = error.orEmpty()
            visibility = if (error.isNullOrBlank()) View.GONE else View.VISIBLE
        }

        binding.btnToggleService.setText(
            if (status.running) R.string.action_stop else R.string.action_start
        )
        binding.btnRevoke.visibility =
            if (Settings.hasAnyDeviceToken(this)) View.VISIBLE else View.GONE

        binding.progress.visibility = if (
            status.phase == GatewayState.Phase.POLLING ||
            status.phase == GatewayState.Phase.SENDING
        ) View.VISIBLE else View.GONE
    }

    private fun formatChannelsSummary(): String {
        val subs = Settings.selectedSubscriptions(this)
        if (subs.isEmpty()) return getString(R.string.value_none)

        return subs.joinToString("\n") { subId ->
            val label = Sims.labelFor(this, simOptions, subId)
            val token = Settings.deviceTokenFor(this, subId)
            val serverId = Settings.serverDeviceIdFor(this, subId)
            if (token.isNullOrBlank()) {
                "$label · ${getString(R.string.sim_not_registered)}"
            } else {
                val idPrefix = if (serverId > 0) {
                    "${getString(R.string.sim_registered_id, serverId)} · "
                } else {
                    ""
                }
                "$idPrefix$label  [${maskTokenShort(token)}]"
            }
        }
    }

    private fun maskTokenShort(token: String): String =
        if (token.length <= 12) token else "${token.take(6)}…${token.takeLast(4)}"

    private fun copyTokens() {
        val subs = Settings.selectedSubscriptions(this)
        val lines = subs.mapNotNull { subId ->
            val token = Settings.deviceTokenFor(this, subId) ?: return@mapNotNull null
            val serverId = Settings.serverDeviceIdFor(this, subId)
            val label = Sims.labelFor(this, simOptions, subId)
            val idPart = if (serverId > 0) "ID #$serverId ($label)" else label
            "$idPart: $token"
        }
        if (lines.isEmpty()) return
        val clipboard = getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager
        clipboard.setPrimaryClip(ClipData.newPlainText("device_tokens", lines.joinToString("\n")))
        toast(getString(R.string.action_copied))
    }

    // ----------------------------------------------------------------- actions

    private fun toggleService() {
        if (GatewayState.status.value.running) {
            SmsGatewayService.stop(this)
        } else {
            if (!Settings.isConfigured(this)) {
                showSetup(true)
                toast(getString(R.string.msg_no_server_configured))
                return
            }
            SmsGatewayService.start(this)
        }
    }

    private fun ping() {
        if (!Settings.isConfigured(this)) {
            showSetup(true)
            toast(getString(R.string.msg_no_server_configured))
            return
        }
        binding.btnPing.isEnabled = false
        val server = Settings.serverUrl(this)
        val apiKey = Settings.apiKey(this).orEmpty()
        val subs = Settings.selectedSubscriptions(this)
        val baseName = Settings.deviceName(this)
        val currentSims = simOptions

        lifecycleScope.launch {
            val outcome = withContext(Dispatchers.IO) {
                runCatching {
                    var totalPending = 0
                    for (subId in subs) {
                        val simLabel = Sims.labelFor(this@MainActivity, currentSims, subId)
                        var token = Settings.deviceTokenFor(this@MainActivity, subId)
                        if (token.isNullOrBlank()) {
                            val reg = ApiClient(server, apiKey, null).register(
                                deviceName = Settings.deviceNameFor(baseName, subId, currentSims),
                                installId = Settings.installIdFor(this@MainActivity, subId),
                                manufacturer = Build.MANUFACTURER ?: "Android",
                                model = Build.MODEL ?: "device",
                                osVersion = Build.VERSION.RELEASE ?: "?",
                                simLabel = simLabel
                            )
                            token = reg.getString("device_token")
                            val serverId = reg.optInt("device_id", 0)
                            Settings.setDeviceTokenFor(this@MainActivity, subId, token)
                            Settings.setServerDeviceIdFor(this@MainActivity, subId, serverId)
                        }
                        val hb = ApiClient(server, apiKey, token).heartbeat(simLabel)
                        val serverId = hb.optInt("device_id", 0)
                        if (serverId > 0) {
                            Settings.setServerDeviceIdFor(this@MainActivity, subId, serverId)
                        }
                        totalPending += hb.optInt("pending", 0)
                    }
                    totalPending
                }
            }
            binding.btnPing.isEnabled = true
            outcome.onSuccess { pending ->
                db.add(Level.INFO, getString(R.string.log_ping_ok, pending))
                refreshSims()
                render(GatewayState.status.value)
                toast(getString(R.string.msg_ping_ok))
            }.onFailure { error ->
                db.add(Level.ERROR, getString(R.string.log_ping_fail, error.message))
                toast(error.message ?: "Error")
            }
        }
    }

    private fun confirmRevoke() {
        MaterialAlertDialogBuilder(this)
            .setTitle(R.string.confirm_revoke_title)
            .setMessage(R.string.confirm_revoke_body)
            .setPositiveButton(R.string.action_confirm) { _, _ ->
                Settings.clearAllDeviceTokens(this)
                db.add(Level.WARN, getString(R.string.log_token_erased))
                refreshSims()
                render(GatewayState.status.value)
                toast(getString(R.string.msg_token_erased))
            }
            .setNegativeButton(R.string.action_cancel, null)
            .show()
    }

    private fun confirmClearLog() {
        MaterialAlertDialogBuilder(this)
            .setTitle(R.string.confirm_clear_title)
            .setMessage(R.string.confirm_clear_body)
            .setPositiveButton(R.string.action_confirm) { _, _ -> db.clear() }
            .setNegativeButton(R.string.action_cancel, null)
            .show()
    }

    // ------------------------------------------------------------- permissions

    private fun requiredPermissions(): Array<String> = buildList {
        add(Manifest.permission.SEND_SMS)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            add(Manifest.permission.POST_NOTIFICATIONS)
        }
    }.filter {
        ContextCompat.checkSelfPermission(this, it) != PackageManager.PERMISSION_GRANTED
    }.toTypedArray()

    /**
     * Triggered right after tapping "Continue" on the welcome screen so both
     * Send SMS and Phone State (SIM/eSIM discovery) are requested upfront.
     */
    private fun requestInitialPermissions() {
        val toRequest = buildList {
            add(Manifest.permission.SEND_SMS)
            add(Manifest.permission.READ_PHONE_STATE)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                add(Manifest.permission.POST_NOTIFICATIONS)
            }
        }.filter {
            ContextCompat.checkSelfPermission(this, it) != PackageManager.PERMISSION_GRANTED
        }.toTypedArray()

        if (toRequest.isNotEmpty()) {
            permissionLauncher.launch(toRequest)
        }
    }

    private fun missingPhonePermission(): Boolean = !Sims.hasPermission(this)

    private fun requestMissingPermissions() {
        val missing = buildList {
            addAll(requiredPermissions())
            if (missingPhonePermission()) {
                add(Manifest.permission.READ_PHONE_STATE)
            }
        }.distinct().toTypedArray()
        if (missing.isNotEmpty()) permissionLauncher.launch(missing)
    }

    private fun batteryOptimised(): Boolean {
        val power = getSystemService(PowerManager::class.java) ?: return true
        return power.isIgnoringBatteryOptimizations(packageName)
    }

    private fun missingDefaultSmsRole(): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return false
        val roles = getSystemService(RoleManager::class.java) ?: return false
        if (!roles.isRoleAvailable(RoleManager.ROLE_SMS)) return false
        if (roles.isRoleHeld(RoleManager.ROLE_SMS)) return false
        return runCatching { roles.createRequestRoleIntent(RoleManager.ROLE_SMS) }.isSuccess
    }

    private fun currentPermAction(): PermAction = when {
        requiredPermissions().isNotEmpty() -> PermAction.GRANT
        missingPhonePermission() -> PermAction.PHONE
        !batteryOptimised() -> PermAction.BATTERY
        missingDefaultSmsRole() -> PermAction.SMS_ROLE
        else -> PermAction.NONE
    }

    private fun updatePermissionCard() {
        when (currentPermAction()) {
            PermAction.GRANT -> {
                binding.cardPerms.visibility = View.VISIBLE
                binding.permTitle.setText(R.string.perm_required_title)
                binding.permBody.setText(R.string.perm_required_body)
                binding.btnPermAction.setText(R.string.perm_grant)
            }
            PermAction.PHONE -> {
                binding.cardPerms.visibility = View.VISIBLE
                binding.permTitle.setText(R.string.perm_phone_title)
                binding.permBody.setText(R.string.perm_phone_body)
                binding.btnPermAction.setText(R.string.perm_grant)
            }
            PermAction.BATTERY -> {
                binding.cardPerms.visibility = View.VISIBLE
                binding.permTitle.setText(R.string.perm_battery_title)
                binding.permBody.setText(R.string.perm_battery_body)
                binding.btnPermAction.setText(R.string.perm_battery_open)
            }
            PermAction.SMS_ROLE -> {
                binding.cardPerms.visibility = View.VISIBLE
                binding.permTitle.setText(R.string.perm_sms_blocked_title)
                binding.permBody.setText(R.string.perm_sms_blocked_body)
                binding.btnPermAction.setText(R.string.perm_sms_blocked_open)
            }
            PermAction.NONE -> binding.cardPerms.visibility = View.GONE
        }
    }

    private fun onPermAction() {
        when (currentPermAction()) {
            PermAction.GRANT -> requestMissingPermissions()
            PermAction.PHONE -> permissionLauncher.launch(arrayOf(Manifest.permission.READ_PHONE_STATE))
            PermAction.BATTERY -> {
                val request = android.provider.Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS
                val list = android.provider.Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS
                val intent = Intent(request, Uri.parse("package:$packageName"))
                runCatching { startActivity(intent) }
                    .onFailure {
                        runCatching { startActivity(Intent(list)) }
                    }
            }
            PermAction.SMS_ROLE -> requestSmsRole()
            PermAction.NONE -> Unit
        }
    }

    private fun requestSmsRole() {
        val roles = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            getSystemService(RoleManager::class.java)
        } else {
            null
        }

        if (roles != null) {
            val request = runCatching { roles.createRequestRoleIntent(RoleManager.ROLE_SMS) }.getOrNull()
            if (request != null) {
                runCatching { roleLauncher.launch(request) }.onSuccess { return }
            }
        }

        runCatching { startActivity(Intent(TelephonyIntents.ACTION_CHANGE_DEFAULT)) }
            .onSuccess { return }

        openAppSettings()
    }

    private fun openAppSettings() {
        val intent = Intent(
            android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
            Uri.parse("package:$packageName")
        )
        runCatching { startActivity(intent) }
    }

    // ------------------------------------------------------------------ log

    private fun toggleLog() {
        applyLogCollapsed(binding.listLog.visibility == View.VISIBLE, save = true)
    }

    private fun applyLogCollapsed(collapsed: Boolean, save: Boolean) {
        val params = binding.logPanel.layoutParams as LinearLayout.LayoutParams

        if (collapsed) {
            params.height = LinearLayout.LayoutParams.WRAP_CONTENT
            params.weight = 0f
            binding.listLog.visibility = View.GONE
            binding.txtLogEmpty.visibility = View.GONE
        } else {
            params.height = 0
            params.weight = LOG_PANEL_WEIGHT
            binding.listLog.visibility = View.VISIBLE
            binding.txtLogEmpty.visibility = if (adapter.currentList.isEmpty()) View.VISIBLE else View.GONE
        }

        binding.logPanel.layoutParams = params
        binding.logChevron.setImageResource(
            if (collapsed) R.drawable.ic_chevron_right else R.drawable.ic_chevron_down
        )
        binding.logHeader.contentDescription = getString(
            if (collapsed) R.string.action_expand_log else R.string.action_collapse_log
        )
        if (save) Settings.setLogCollapsed(this, collapsed)
    }

    // ----------------------------------------------------------- languages

    private fun setupLanguagePicker() {
        val labels = listOf(
            getString(R.string.lang_system),
            getString(R.string.lang_pt),
            getString(R.string.lang_es),
            getString(R.string.lang_en),
            getString(R.string.lang_fr)
        )

        binding.inputLanguage.setAdapter(FixedListAdapter(this, labels))
        binding.inputLanguage.threshold = 0

        val stored = Settings.language(this)
        val index = UiLanguage.SUPPORTED.indexOf(stored).takeIf { it >= 0 } ?: 0
        pendingLanguage = UiLanguage.SUPPORTED[index]
        binding.inputLanguage.setText(labels[index], false)
        binding.inputLanguage.setOnItemClickListener { _, _, position, _ ->
            pendingLanguage = UiLanguage.SUPPORTED[position]
        }
    }

    private fun commitLanguage(): Boolean {
        val previous = Settings.language(this)
        if (pendingLanguage == previous) return false

        Settings.setLanguage(this, pendingLanguage)
        UiLanguage.apply(pendingLanguage)
        return true
    }

    // ------------------------------------------------------- Multi-SIM / eSIM

    private fun refreshSims() {
        simOptions = Sims.active(this)
        val hasPerm = Sims.hasPermission(this)
        val container = binding.containerSimChoices
        container.removeAllViews()

        if (!hasPerm) {
            binding.txtSimHelper.text = getString(R.string.sim_permission_needed)
            binding.txtSimHelper.visibility = View.VISIBLE
            binding.btnGrantSimPerm.visibility = View.VISIBLE
        } else if (simOptions.isEmpty()) {
            binding.txtSimHelper.text = getString(R.string.sim_none)
            binding.txtSimHelper.visibility = View.VISIBLE
            binding.btnGrantSimPerm.visibility = View.GONE
        } else {
            binding.txtSimHelper.visibility = View.GONE
            binding.btnGrantSimPerm.visibility = View.GONE
        }

        if (draftSelectedSubs.isEmpty()) {
            draftSelectedSubs.addAll(Settings.selectedSubscriptions(this))
        }

        // Build checkable list: [Automatic] + every detected physical SIM & eSIM
        // (plus any previously saved subscription ID that may be temporarily inactive).
        val items = ArrayList<Pair<Int, String>>()
        val autoId = Settings.serverDeviceIdFor(this, Sims.AUTO_SUBSCRIPTION_ID)
        val autoLabel = if (autoId > 0) {
            "${getString(R.string.sim_auto)}  [${getString(R.string.sim_registered_id, autoId)}]"
        } else {
            getString(R.string.sim_auto)
        }
        items += Sims.AUTO_SUBSCRIPTION_ID to autoLabel

        val listedIds = HashSet<Int>()
        listedIds += Sims.AUTO_SUBSCRIPTION_ID

        for (opt in simOptions) {
            listedIds += opt.subscriptionId
            val srvId = Settings.serverDeviceIdFor(this, opt.subscriptionId)
            val text = if (srvId > 0) {
                "${opt.displayLabel}  [${getString(R.string.sim_registered_id, srvId)}]"
            } else {
                opt.displayLabel
            }
            items += opt.subscriptionId to text
        }

        for (savedSub in draftSelectedSubs.toList()) {
            if (savedSub != Sims.AUTO_SUBSCRIPTION_ID && savedSub !in listedIds) {
                val srvId = Settings.serverDeviceIdFor(this, savedSub)
                val suffix = if (srvId > 0) " [${getString(R.string.sim_registered_id, srvId)}]" else ""
                items += savedSub to "${getString(R.string.sim_unavailable)} (#$savedSub)$suffix"
            }
        }

        val checkBoxes = HashMap<Int, MaterialCheckBox>()
        var updatingChecks = false

        for ((subId, title) in items) {
            val cb = MaterialCheckBox(this).apply {
                layoutParams = LinearLayout.LayoutParams(
                    LinearLayout.LayoutParams.MATCH_PARENT,
                    LinearLayout.LayoutParams.WRAP_CONTENT
                )
                text = title
                isChecked = draftSelectedSubs.contains(subId)
            }
            checkBoxes[subId] = cb
            cb.setOnCheckedChangeListener { _, checked ->
                if (updatingChecks) return@setOnCheckedChangeListener
                updatingChecks = true
                if (subId == Sims.AUTO_SUBSCRIPTION_ID) {
                    if (checked) {
                        draftSelectedSubs.clear()
                        draftSelectedSubs.add(Sims.AUTO_SUBSCRIPTION_ID)
                        checkBoxes.forEach { (id, box) ->
                            if (id != Sims.AUTO_SUBSCRIPTION_ID) box.isChecked = false
                        }
                    } else if (draftSelectedSubs.size <= 1) {
                        // Keep at least one option selected
                        cb.isChecked = true
                    } else {
                        draftSelectedSubs.remove(Sims.AUTO_SUBSCRIPTION_ID)
                    }
                } else {
                    if (checked) {
                        draftSelectedSubs.remove(Sims.AUTO_SUBSCRIPTION_ID)
                        checkBoxes[Sims.AUTO_SUBSCRIPTION_ID]?.isChecked = false
                        draftSelectedSubs.add(subId)
                    } else {
                        draftSelectedSubs.remove(subId)
                        if (draftSelectedSubs.isEmpty()) {
                            draftSelectedSubs.add(Sims.AUTO_SUBSCRIPTION_ID)
                            checkBoxes[Sims.AUTO_SUBSCRIPTION_ID]?.isChecked = true
                        }
                    }
                }
                updatingChecks = false
            }
            container.addView(cb)
        }
    }

    private object TelephonyIntents {
        const val ACTION_CHANGE_DEFAULT = "android.provider.Telephony.ACTION_CHANGE_DEFAULT"
    }

    private companion object {
        const val LOG_PANEL_WEIGHT = 1.4f
        const val SPLASH_DURATION_MS = 3_500L
        const val STATE_SPLASH_DONE = "splash_done"
        const val STATE_WELCOME_DONE = "welcome_done"
    }

    // -------------------------------------------------------------------- misc

    private fun refreshLog() {
        val entries = db.recent(200)
        adapter.submitList(entries)

        if (binding.listLog.visibility == View.VISIBLE) {
            binding.txtLogEmpty.visibility = if (entries.isEmpty()) View.VISIBLE else View.GONE
        }

        binding.logTitle.text = if (entries.isEmpty()) {
            getString(R.string.log_title)
        } else {
            getString(R.string.log_title_count, entries.size)
        }
    }

    private fun toast(message: String) =
        Toast.makeText(this, message, Toast.LENGTH_SHORT).show()
}
