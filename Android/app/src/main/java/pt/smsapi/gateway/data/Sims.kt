package pt.smsapi.gateway.data

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.telephony.SubscriptionInfo
import android.telephony.SubscriptionManager
import androidx.core.content.ContextCompat
import pt.smsapi.gateway.R

/**
 * One active SIM or eSIM subscription on the device.
 *
 * [subscriptionId] is the stable Android subscription identifier expected by
 * SmsManager.createForSubscriptionId() and used to derive a separate device ID
 * on the gateway server for each card.
 */
data class SimOption(
    val subscriptionId: Int,
    val slotIndex: Int,
    val isEmbedded: Boolean,
    val carrierName: String,
    val displayLabel: String,
    val shortLabel: String
)

/**
 * Reads active physical SIMs and eSIM profiles via SubscriptionManager.
 */
object Sims {

    const val AUTO_SUBSCRIPTION_ID = -1

    fun hasPermission(context: Context): Boolean {
        return ContextCompat.checkSelfPermission(context, Manifest.permission.READ_PHONE_STATE) ==
            PackageManager.PERMISSION_GRANTED
    }

    @SuppressLint("MissingPermission")
    fun activeCount(context: Context): Int = try {
        context.getSystemService(SubscriptionManager::class.java)?.activeSubscriptionInfoList?.size ?: 0
    } catch (e: Exception) {
        try {
            context.getSystemService(SubscriptionManager::class.java)?.activeSubscriptionInfoCount ?: 0
        } catch (ignored: Exception) {
            0
        }
    }

    @SuppressLint("MissingPermission")
    fun active(context: Context): List<SimOption> {
        val manager = context.getSystemService(SubscriptionManager::class.java) ?: return emptyList()

        val infos: List<SubscriptionInfo> = try {
            manager.activeSubscriptionInfoList?.toList().orEmpty()
        } catch (e: SecurityException) {
            return emptyList()
        } catch (e: Exception) {
            return emptyList()
        }

        val sorted = infos.sortedWith(
            compareBy<SubscriptionInfo>(
                { if (it.simSlotIndex >= 0) it.simSlotIndex else 99 },
                { it.subscriptionId }
            )
        )

        val totalEmbedded = sorted.count {
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.P && it.isEmbedded
        }
        var embeddedIndex = 0

        val preliminary = sorted.map { info ->
            val embedded = Build.VERSION.SDK_INT >= Build.VERSION_CODES.P && info.isEmbedded
            val slot = if (info.simSlotIndex >= 0) info.simSlotIndex + 1 else 0
            val kindPrefix = when {
                embedded && totalEmbedded > 1 -> "eSIM ${++embeddedIndex}"
                embedded -> "eSIM"
                slot > 0 -> "SIM $slot"
                else -> "SIM #${info.subscriptionId}"
            }

            val carrier = info.carrierName?.toString()?.trim().orEmpty()
            val customName = info.displayName?.toString()?.trim().orEmpty()
            val hasMeaningfulCustomName = customName.isNotEmpty() &&
                !customName.equals(carrier, ignoreCase = true) &&
                !customName.equals(kindPrefix, ignoreCase = true) &&
                !customName.matches(Regex("^(SIM|CARD)\\s*\\d+$", RegexOption.IGNORE_CASE))

            val detail = when {
                hasMeaningfulCustomName && carrier.isNotEmpty() -> "$customName ($carrier)"
                hasMeaningfulCustomName -> customName
                carrier.isNotEmpty() -> carrier
                else -> ""
            }

            val display = if (detail.isEmpty()) kindPrefix else "$kindPrefix · $detail"
            val short = when {
                hasMeaningfulCustomName -> "$kindPrefix · $customName"
                carrier.isNotEmpty() -> "$kindPrefix · $carrier"
                else -> kindPrefix
            }

            SimOption(
                subscriptionId = info.subscriptionId,
                slotIndex = slot,
                isEmbedded = embedded,
                carrierName = carrier,
                displayLabel = display,
                shortLabel = short
            )
        }

        // Disambiguate if two active profiles still ended up with identical labels.
        val labelCounts = preliminary.groupingBy { it.displayLabel }.eachCount()
        return preliminary.map { opt ->
            if ((labelCounts[opt.displayLabel] ?: 0) > 1) {
                opt.copy(
                    displayLabel = "${opt.displayLabel} (#${opt.subscriptionId})",
                    shortLabel = "${opt.shortLabel} (#${opt.subscriptionId})"
                )
            } else {
                opt
            }
        }
    }

    /** The option matching [subscriptionId], or null when it is no longer active. */
    fun find(options: List<SimOption>, subscriptionId: Int): SimOption? =
        options.firstOrNull { it.subscriptionId == subscriptionId }

    fun labelFor(context: Context, options: List<SimOption>, subscriptionId: Int): String = when {
        subscriptionId == AUTO_SUBSCRIPTION_ID && options.isNotEmpty() ->
            context.getString(R.string.sim_auto_with_card, options.first().shortLabel)

        subscriptionId == AUTO_SUBSCRIPTION_ID ->
            context.getString(R.string.sim_auto_short)

        else -> find(options, subscriptionId)?.displayLabel
            ?: "${context.getString(R.string.sim_unavailable)} (#$subscriptionId)"
    }
}
