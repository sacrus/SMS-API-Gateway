package pt.smsapi.gateway.sms

import android.app.Activity
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import android.telephony.SmsManager
import android.util.Log
import kotlinx.coroutines.suspendCancellableCoroutine
import pt.smsapi.gateway.data.Sims
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicReference
import kotlin.coroutines.resume

data class SmsResult(val ok: Boolean, val error: String?, val parts: Int, val subscriptionId: Int)

class SmsSender(private val context: Context) {

    /**
     * Sends [body] through the given [subscriptionId], or through the system
     * default SIM when [subscriptionId] is [Sims.AUTO_SUBSCRIPTION_ID].
     *
     * When a specific SIM/eSIM subscription is pinned, it never silently falls
     * back to a different SIM card, preventing messages queued for SIM 2 from
     * accidentally leaving via SIM 1.
     */
    suspend fun send(phone: String, body: String, subscriptionId: Int = Sims.AUTO_SUBSCRIPTION_ID): SmsResult =
        suspendCancellableCoroutine { continuation ->
            if (body.isBlank()) {
                continuation.resume(SmsResult(false, "empty message", 0, subscriptionId))
                return@suspendCancellableCoroutine
            }

            val manager = resolveManager(subscriptionId)
            if (manager == null) {
                continuation.resume(SmsResult(false, "SMS service or selected SIM unavailable", 0, subscriptionId))
                return@suspendCancellableCoroutine
            }

            val requestId = UUID.randomUUID().toString()
            val parts = ArrayList<String>()
            parts.addAll(manager.divideMessage(body))
            if (parts.isEmpty()) parts.add(body)
            val aggregation = Aggregation(parts.size, subscriptionId)
            registry[requestId] = aggregation

            aggregation.onDone = { result ->
                registry.remove(requestId)
                if (continuation.isActive) continuation.resume(result)
            }
            continuation.invokeOnCancellation { registry.remove(requestId) }

            try {
                val intents = ArrayList<PendingIntent>(parts.size)
                for (index in parts.indices) {
                    val intent = Intent(context, SmsResultReceiver::class.java).apply {
                        action = ACTION_SENT
                        putExtra(EXTRA_REQUEST_ID, requestId)
                        putExtra(EXTRA_PARTS, parts.size)
                    }
                    intents += PendingIntent.getBroadcast(
                        context,
                        (requestId.hashCode() * 31 + index) and 0x7FFF_FFFF,
                        intent,
                        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
                    )
                }
                if (parts.size > 1) {
                    manager.sendMultipartTextMessage(phone, null, parts, intents, null)
                } else {
                    manager.sendTextMessage(phone, null, body, intents[0], null)
                }
            } catch (e: Exception) {
                registry.remove(requestId)
                if (continuation.isActive) {
                    val reason = describeException(e)
                    Log.w(TAG, "Failed to send SMS to $phone", e)
                    continuation.resume(SmsResult(false, reason, parts.size, subscriptionId))
                }
            }
        }

    private fun resolveManager(subscriptionId: Int): SmsManager? {
        val defaultManager = try {
            context.getSystemService(SmsManager::class.java)
        } catch (e: Exception) {
            null
        }

        if (subscriptionId == Sims.AUTO_SUBSCRIPTION_ID) {
            return defaultManager ?: try {
                @Suppress("DEPRECATION")
                SmsManager.getDefault()
            } catch (e: Exception) {
                null
            }
        }

        return try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                defaultManager?.createForSubscriptionId(subscriptionId)
            } else {
                @Suppress("DEPRECATION")
                SmsManager.getSmsManagerForSubscriptionId(subscriptionId)
            }
        } catch (e: Exception) {
            Log.w(TAG, "Subscription $subscriptionId unavailable", e)
            null
        }
    }

    private fun describeException(e: Exception): String = when (e) {
        is SecurityException -> "missing SEND_SMS permission"
        is IllegalArgumentException -> "invalid destination number or SIM subscription"
        else -> e.message ?: "send failed (${e.javaClass.simpleName})"
    }

    private class Aggregation(private val total: Int, private val subscriptionId: Int) {
        private val remaining = AtomicInteger(total)
        private val failures = AtomicInteger(0)
        private val firstError = AtomicReference<String?>(null)

        @Volatile
        var onDone: ((SmsResult) -> Unit)? = null

        fun report(resultCode: Int) {
            if (resultCode != Activity.RESULT_OK) {
                failures.incrementAndGet()
                firstError.compareAndSet(null, describe(resultCode))
            }
            if (remaining.decrementAndGet() == 0) {
                onDone?.invoke(SmsResult(failures.get() == 0, firstError.get(), total, subscriptionId))
            }
        }
    }

    companion object {
        const val ACTION_SENT = "pt.smsapi.gateway.SMS_SENT"
        const val EXTRA_REQUEST_ID = "request_id"
        const val EXTRA_PARTS = "parts"

        private val registry = ConcurrentHashMap<String, Aggregation>()

        private const val TAG = "SmsSender"

        internal fun dispatch(requestId: String, resultCode: Int) {
            registry[requestId]?.report(resultCode)
        }

        fun describe(resultCode: Int): String = when (resultCode) {
            Activity.RESULT_OK -> "sent"
            1 -> "generic modem failure"
            2 -> "radio off / no network service"
            3 -> "null PDU"
            4 -> "no cellular service"
            5 -> "invalid destination or content"
            6 -> "modem memory full"
            8 -> "SMS limit exceeded"
            12 -> "operation blocked by OS"
            else -> "modem error code $resultCode"
        }
    }
}
