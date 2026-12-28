package pt.smsapi.gateway.data

import android.content.Context
import android.content.res.Resources
import androidx.appcompat.app.AppCompatDelegate
import androidx.core.os.ConfigurationCompat
import androidx.core.os.LocaleListCompat
import java.util.Locale

/**
 * UI language handling.
 *
 * When set to [SYSTEM] (""), follows the phone's primary system language if
 * translated (`pt`, `es`, `en`, `fr`), or falls back explicitly to English (`en`)
 * whenever the system language is not among the app's translations.
 */
object UiLanguage {

    const val SYSTEM = ""
    const val DEFAULT_FALLBACK = "en"

    private val TRANSLATED_TAGS = setOf("pt", "es", "en", "fr")

    /** BCP-47 tags offered in the picker, in display order. */
    val SUPPORTED = listOf(SYSTEM, "pt", "es", "en", "fr")

    fun isSupported(tag: String): Boolean = SUPPORTED.contains(tag)

    /** Resolves the effective BCP-47 language tag to pass to AppCompat. */
    private fun resolveTargetTag(choice: String): String {
        if (choice.isNotEmpty()) return choice
        val sysLocale: Locale? = ConfigurationCompat.getLocales(Resources.getSystem().configuration)[0]
        val sysLang = sysLocale?.language?.lowercase(Locale.ROOT).orEmpty()
        return if (sysLang in TRANSLATED_TAGS) "" else DEFAULT_FALLBACK
    }

    /**
     * Applies the stored language. Called from Application.onCreate, before any
     * activity exists, so the very first screen (including the welcome screen)
     * renders in the right language.
     */
    fun applyStored(context: Context) {
        apply(Settings.language(context))
    }

    fun apply(choice: String) {
        val target = resolveTargetTag(choice)
        val current = AppCompatDelegate.getApplicationLocales().toLanguageTags()
        if (current == target) return

        runCatching {
            AppCompatDelegate.setApplicationLocales(
                if (target.isEmpty()) LocaleListCompat.getEmptyLocaleList()
                else LocaleListCompat.forLanguageTags(target)
            )
        }
    }
}
