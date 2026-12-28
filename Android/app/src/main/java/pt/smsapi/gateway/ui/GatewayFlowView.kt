package pt.smsapi.gateway.ui

import android.animation.ValueAnimator
import android.content.Context
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.DashPathEffect
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Path
import android.graphics.RectF
import android.graphics.Shader
import android.graphics.Typeface
import android.util.AttributeSet
import android.view.View
import android.view.animation.LinearInterpolator
import pt.smsapi.gateway.R
import kotlin.math.PI
import kotlin.math.cos
import kotlin.math.min
import kotlin.math.sin

/**
 * Animated vector flowchart shown on the first-run welcome screen:
 *   [Website / App]  --->  [PHP Server]  --->  [Android SIM/eSIM]  --->  [SMS Sent]
 *
 * Drawn directly on Canvas so it scales crisply to every density, translates its
 * labels automatically with the active locale, and adds zero asset weight.
 */
class GatewayFlowView @JvmOverloads constructor(
    context: Context,
    attrs: AttributeSet? = null,
    defStyleAttr: Int = 0
) : View(context, attrs, defStyleAttr) {

    private var phase = 0f
    private var animator: ValueAnimator? = null

    private val density = resources.displayMetrics.density
    private val scaledDensity = resources.displayMetrics.scaledDensity
    private fun dp(value: Float): Float = value * density
    private fun sp(value: Float): Float = value * scaledDensity

    private val cardRect = RectF()
    private val tempRect = RectF()
    private val iconPath = Path()

    private val bgPaint = Paint(Paint.ANTI_ALIAS_FLAG)
    private val borderPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = dp(1.4f)
        color = Color.parseColor("#332DD4BF")
    }
    private val gridPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = dp(0.7f)
        color = Color.parseColor("#142DD4BF")
    }
    private val linePaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = dp(2.2f)
        strokeCap = Paint.Cap.ROUND
        color = Color.parseColor("#552DD4BF")
    }
    private val nodeFillPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.FILL
    }
    private val nodeStrokePaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = dp(1.8f)
    }
    private val iconPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = dp(1.9f)
        strokeCap = Paint.Cap.ROUND
        strokeJoin = Paint.Join.ROUND
        color = Color.WHITE
    }
    private val iconFillPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.FILL
        color = Color.WHITE
    }
    private val packetPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.FILL
    }
    private val labelPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        textAlign = Paint.Align.CENTER
        typeface = Typeface.create(Typeface.DEFAULT, Typeface.BOLD)
        textSize = sp(11f)
        color = Color.parseColor("#E6F4F1")
    }
    private val captionBgPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.FILL
        color = Color.parseColor("#2414B8A6")
    }
    private val captionPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        textAlign = Paint.Align.CENTER
        typeface = Typeface.MONOSPACE
        textSize = sp(10.5f)
        color = Color.parseColor("#7CEEE1")
    }

    private val accentColors = intArrayOf(
        Color.parseColor("#14B8A6"), // Website / App
        Color.parseColor("#38BDF8"), // PHP Server
        Color.parseColor("#10B981"), // Android SIM / eSIM
        Color.parseColor("#34D399")  // SMS Sent
    )

    override fun onAttachedToWindow() {
        super.onAttachedToWindow()
        startAnimationLoop()
    }

    override fun onDetachedFromWindow() {
        stopAnimationLoop()
        super.onDetachedFromWindow()
    }

    override fun onVisibilityChanged(changedView: View, visibility: Int) {
        super.onVisibilityChanged(changedView, visibility)
        if (visibility == VISIBLE && isAttachedToWindow) {
            startAnimationLoop()
        } else {
            stopAnimationLoop()
        }
    }

    private fun startAnimationLoop() {
        if (animator?.isRunning == true) return
        animator = ValueAnimator.ofFloat(0f, 1f).apply {
            duration = 3600L
            repeatCount = ValueAnimator.INFINITE
            repeatMode = ValueAnimator.RESTART
            interpolator = LinearInterpolator()
            addUpdateListener {
                phase = it.animatedValue as Float
                postInvalidateOnAnimation()
            }
            start()
        }
    }

    private fun stopAnimationLoop() {
        animator?.cancel()
        animator = null
    }

    override fun onSizeChanged(w: Int, h: Int, oldw: Int, oldh: Int) {
        super.onSizeChanged(w, h, oldw, oldh)
        bgPaint.shader = LinearGradient(
            0f, 0f, w.toFloat(), h.toFloat(),
            intArrayOf(
                Color.parseColor("#06171E"),
                Color.parseColor("#0B2630"),
                Color.parseColor("#06141B")
            ),
            floatArrayOf(0f, 0.55f, 1f),
            Shader.TileMode.CLAMP
        )
    }

    override fun onDraw(canvas: Canvas) {
        super.onDraw(canvas)
        val w = width.toFloat()
        val h = height.toFloat()
        if (w <= 0f || h <= 0f) return

        val pad = dp(2f)
        cardRect.set(pad, pad, w - pad, h - pad)
        val corner = dp(18f)
        canvas.drawRoundRect(cardRect, corner, corner, bgPaint)

        // Subtle background grid
        val step = dp(26f)
        var gx = cardRect.left + step
        while (gx < cardRect.right) {
            canvas.drawLine(gx, cardRect.top + dp(8f), gx, cardRect.bottom - dp(8f), gridPaint)
            gx += step
        }
        var gy = cardRect.top + step
        while (gy < cardRect.bottom) {
            canvas.drawLine(cardRect.left + dp(8f), gy, cardRect.right - dp(8f), gy, gridPaint)
            gy += step
        }

        canvas.drawRoundRect(cardRect, corner, corner, borderPaint)

        // 4 node centers
        val marginX = w * 0.125f
        val span = (w - 2f * marginX) / 3f
        val centerY = h * 0.37f
        val nodeRadius = min(dp(25f), span * 0.32f)
        val xs = FloatArray(4) { i -> marginX + i * span }

        // Animated marching dashed connectors between nodes
        val dashLen = dp(5f)
        val gapLen = dp(4.5f)
        linePaint.pathEffect = DashPathEffect(
            floatArrayOf(dashLen, gapLen),
            -phase * (dashLen + gapLen) * 6f
        )
        for (i in 0 until 3) {
            val x1 = xs[i] + nodeRadius + dp(3f)
            val x2 = xs[i + 1] - nodeRadius - dp(3f)
            if (x2 > x1) {
                canvas.drawLine(x1, centerY, x2, centerY, linePaint)
            }
        }

        // Determine active travelling packet position across the 3 segments (0..0.82), pause at node 4 (0.82..1.0)
        val travelFraction = (phase / 0.82f).coerceIn(0f, 1f)
        val floatIndex = travelFraction * 3f
        val activeSegment = floatIndex.toInt().coerceIn(0, 2)
        val segT = (floatIndex - activeSegment).coerceIn(0f, 1f)
        val packetX = if (phase <= 0.82f) {
            xs[activeSegment] + (xs[activeSegment + 1] - xs[activeSegment]) * segT
        } else {
            xs[3]
        }
        val activeNode = when {
            phase > 0.80f -> 3
            segT < 0.25f -> activeSegment
            segT > 0.75f -> activeSegment + 1
            else -> -1
        }

        // Draw radio waves around Node 3 (Phone SIM/eSIM) when packet passes node 2->3
        if (floatIndex in 1.55f..2.85f) {
            val waveProgress = ((floatIndex - 1.55f) / 1.30f).coerceIn(0f, 1f)
            for (ring in 0..1) {
                val p = ((waveProgress + ring * 0.45f) % 1f)
                val r = nodeRadius + dp(4f) + p * dp(18f)
                nodeStrokePaint.color = Color.argb(((1f - p) * 140).toInt(), 16, 185, 129)
                tempRect.set(xs[2] - r, centerY - r, xs[2] + r, centerY + r)
                canvas.drawArc(tempRect, -55f, 110f, false, nodeStrokePaint)
            }
        }

        // Labels from localized resources
        val labels = arrayOf(
            context.getString(R.string.flow_node_software),
            context.getString(R.string.flow_node_php),
            context.getString(R.string.flow_node_phone),
            context.getString(R.string.flow_node_sms)
        )

        // Draw the 4 nodes and their icons
        for (i in 0..3) {
            val cx = xs[i]
            val accent = accentColors[i]
            val isHighlighted = (i == activeNode)

            if (isHighlighted) {
                val pulse = 0.5f + 0.5f * sin(phase * 2f * PI.toFloat() * 3f)
                packetPaint.color = Color.argb(
                    (55 + 45 * pulse).toInt(),
                    Color.red(accent),
                    Color.green(accent),
                    Color.blue(accent)
                )
                canvas.drawCircle(cx, centerY, nodeRadius + dp(6f) + pulse * dp(3f), packetPaint)
            }

            nodeFillPaint.color = Color.parseColor("#112E3A")
            canvas.drawCircle(cx, centerY, nodeRadius, nodeFillPaint)

            nodeStrokePaint.strokeWidth = dp(if (isHighlighted) 2.4f else 1.7f)
            nodeStrokePaint.color = accent
            canvas.drawCircle(cx, centerY, nodeRadius, nodeStrokePaint)

            drawNodeIcon(canvas, i, cx, centerY, nodeRadius * 0.48f, accent)

            // Node title underneath
            labelPaint.color = if (isHighlighted) Color.WHITE else Color.parseColor("#CBE4E0")
            canvas.drawText(labels[i], cx, centerY + nodeRadius + dp(17f), labelPaint)
        }

        // Draw the glowing travelling message packet
        if (phase <= 0.84f) {
            val glowColor = accentColors[activeSegment + 1]
            packetPaint.color = Color.argb(
                75,
                Color.red(glowColor),
                Color.green(glowColor),
                Color.blue(glowColor)
            )
            canvas.drawCircle(packetX, centerY, dp(10f), packetPaint)

            packetPaint.color = Color.parseColor("#5EEAD4")
            tempRect.set(
                packetX - dp(6.5f),
                centerY - dp(4.5f),
                packetX + dp(6.5f),
                centerY + dp(4.5f)
            )
            canvas.drawRoundRect(tempRect, dp(2.2f), dp(2.2f), packetPaint)

            // Tiny envelope flap on the moving packet
            iconPaint.strokeWidth = dp(1.2f)
            iconPaint.color = Color.parseColor("#042F2E")
            canvas.drawLine(packetX - dp(5f), centerY - dp(3f), packetX, centerY + dp(0.8f), iconPaint)
            canvas.drawLine(packetX + dp(5f), centerY - dp(3f), packetX, centerY + dp(0.8f), iconPaint)
            iconPaint.color = Color.WHITE
            iconPaint.strokeWidth = dp(1.8f)
        } else {
            // Celebration burst around Node 4 (SMS Delivered)
            val burst = ((phase - 0.84f) / 0.16f).coerceIn(0f, 1f)
            val rays = 8
            nodeStrokePaint.color = Color.argb(((1f - burst) * 200).toInt(), 94, 234, 212)
            nodeStrokePaint.strokeWidth = dp(1.8f)
            for (r in 0 until rays) {
                val angle = (r * (2.0 * PI / rays)).toFloat()
                val r1 = nodeRadius + dp(3f) + burst * dp(4f)
                val r2 = nodeRadius + dp(8f) + burst * dp(8f)
                canvas.drawLine(
                    xs[3] + cos(angle) * r1,
                    centerY + sin(angle) * r1,
                    xs[3] + cos(angle) * r2,
                    centerY + sin(angle) * r2,
                    nodeStrokePaint
                )
            }
        }

        // Bottom caption pill
        val pillH = dp(24f)
        val pillTop = h - pillH - dp(11f)
        tempRect.set(dp(16f), pillTop, w - dp(16f), pillTop + pillH)
        canvas.drawRoundRect(tempRect, pillH / 2f, pillH / 2f, captionBgPaint)
        val caption = context.getString(R.string.flow_caption)
        val textY = tempRect.centerY() - (captionPaint.descent() + captionPaint.ascent()) / 2f
        canvas.drawText(caption, w / 2f, textY, captionPaint)
    }

    private fun drawNodeIcon(canvas: Canvas, index: Int, cx: Float, cy: Float, s: Float, accent: Int) {
        iconPaint.color = Color.WHITE
        iconPaint.strokeWidth = dp(1.8f)
        when (index) {
            0 -> {
                // Browser / Software window with </> prompt
                tempRect.set(cx - s, cy - s * 0.78f, cx + s, cy + s * 0.78f)
                canvas.drawRoundRect(tempRect, dp(3f), dp(3f), iconPaint)
                canvas.drawLine(tempRect.left, cy - s * 0.28f, tempRect.right, cy - s * 0.28f, iconPaint)
                iconPaint.color = accent
                canvas.drawLine(cx - s * 0.35f, cy + s * 0.08f, cx - s * 0.58f, cy + s * 0.28f, iconPaint)
                canvas.drawLine(cx - s * 0.58f, cy + s * 0.28f, cx - s * 0.35f, cy + s * 0.48f, iconPaint)
                canvas.drawLine(cx + s * 0.35f, cy + s * 0.08f, cx + s * 0.58f, cy + s * 0.28f, iconPaint)
                canvas.drawLine(cx + s * 0.58f, cy + s * 0.28f, cx + s * 0.35f, cy + s * 0.48f, iconPaint)
            }
            1 -> {
                // PHP Server / Stacked database cylinders
                val rx = s * 0.85f
                val ry = s * 0.32f
                tempRect.set(cx - rx, cy - s * 0.82f, cx + rx, cy - s * 0.82f + ry * 2f)
                canvas.drawOval(tempRect, iconPaint)
                canvas.drawLine(cx - rx, cy - s * 0.82f + ry, cx - rx, cy + s * 0.52f, iconPaint)
                canvas.drawLine(cx + rx, cy - s * 0.82f + ry, cx + rx, cy + s * 0.52f, iconPaint)
                tempRect.set(cx - rx, cy - ry * 0.3f, cx + rx, cy + ry * 1.7f)
                canvas.drawArc(tempRect, 0f, 180f, false, iconPaint)
                tempRect.set(cx - rx, cy + s * 0.52f - ry, cx + rx, cy + s * 0.52f + ry)
                canvas.drawArc(tempRect, 0f, 180f, false, iconPaint)
            }
            2 -> {
                // Android Smartphone + SIM chip
                tempRect.set(cx - s * 0.62f, cy - s * 0.95f, cx + s * 0.62f, cy + s * 0.95f)
                canvas.drawRoundRect(tempRect, dp(3.2f), dp(3.2f), iconPaint)
                // Inner SIM card notch shape
                iconPaint.color = accent
                iconPath.reset()
                val simL = cx - s * 0.32f
                val simR = cx + s * 0.32f
                val simT = cy - s * 0.38f
                val simB = cy + s * 0.42f
                val cut = s * 0.22f
                iconPath.moveTo(simL, simT)
                iconPath.lineTo(simR - cut, simT)
                iconPath.lineTo(simR, simT + cut)
                iconPath.lineTo(simR, simB)
                iconPath.lineTo(simL, simB)
                iconPath.close()
                canvas.drawPath(iconPath, iconPaint)
            }
            3 -> {
                // SMS Speech Bubble + Checkmark
                iconPath.reset()
                val l = cx - s * 0.92f
                val r = cx + s * 0.92f
                val t = cy - s * 0.78f
                val b = cy + s * 0.48f
                tempRect.set(l, t, r, b)
                canvas.drawRoundRect(tempRect, dp(4f), dp(4f), iconPaint)
                // Checkmark inside bubble
                iconPaint.color = accent
                iconPaint.strokeWidth = dp(2.2f)
                canvas.drawLine(cx - s * 0.38f, cy - s * 0.12f, cx - s * 0.08f, cy + s * 0.18f, iconPaint)
                canvas.drawLine(cx - s * 0.08f, cy + s * 0.18f, cx + s * 0.44f, cy - s * 0.34f, iconPaint)
            }
        }
    }
}
