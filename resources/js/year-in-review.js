import '../css/year-in-review.css';

/**
 * Year in Review story player and canvas exporter.
 *
 * The interactive story is server-rendered DOM, so every slide is readable
 * and testable without JavaScript. This module only controls playback and
 * draws the same slides on a 1080x1920 canvas to export a PNG of the current
 * slide or a WhatsApp-compatible MP4 (H.264 + AAC) of the whole story using
 * WebCodecs and Mediabunny. The video button only appears on browsers that
 * can encode it.
 */

const W = 1080;
const H = 1920;

const C = {
    night: '#1b2320',
    nightDeep: '#161e1b',
    green: '#316d61',
    greenDeep: '#27564c',
    ink: '#322f30',
    inkStrong: '#2a2625',
    coral: '#ee6958',
    coralDeep: '#d95746',
    sage: '#c6d8af',
    sageSoft: '#eef4e6',
    cream: '#fff9ec',
    paper: '#fbfcf9',
    star: '#e8b44a',
};

const SANS = 'Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif';
const SERIF = 'Georgia, "Times New Roman", serif';
const MUSIC_GAIN = 0.8;

const EXPORT_FRAME_RATE = 30;
const EXPORT_VIDEO_BITRATE = 3_000_000;
const EXPORT_AUDIO_BITRATE = 128_000;

const loadedImages = new Map();
const imagePromises = new Map();
let grainCanvas = null;
let videoExportSupportPromise = null;
let mediabunnyPromise = null;
let videoExportModulesPromise = null;

function loadMediabunny() {
    if (!mediabunnyPromise) {
        mediabunnyPromise = import('mediabunny');
    }

    return mediabunnyPromise;
}

/**
 * WhatsApp only accepts standard MP4 with H.264 video and AAC audio. Detect
 * whether the browser can encode that pair (native AAC or the bundled WASM
 * fallback) before revealing the video download button.
 */
function detectVideoExportSupport() {
    if (videoExportSupportPromise) {
        return videoExportSupportPromise;
    }

    videoExportSupportPromise = (async () => {
        try {
            if (
                typeof window === 'undefined' ||
                typeof VideoEncoder === 'undefined' ||
                typeof VideoFrame === 'undefined' ||
                typeof Worker === 'undefined'
            ) {
                return false;
            }

            const { Quality, canEncodeAudio, canEncodeVideo } = await loadMediabunny();
            const videoSupported = await canEncodeVideo('avc', {
                width: W,
                height: H,
                quality: new Quality({ bitrate: EXPORT_VIDEO_BITRATE }),
                frameRate: EXPORT_FRAME_RATE,
            });

            if (!videoSupported) {
                return false;
            }

            const audioSupported = await canEncodeAudio('aac', {
                numberOfChannels: 2,
                sampleRate: 48000,
                quality: new Quality({ bitrate: EXPORT_AUDIO_BITRATE }),
            });

            return audioSupported || (typeof WebAssembly === 'object' && WebAssembly !== null);
        } catch (error) {
            return false;
        }
    })();

    return videoExportSupportPromise;
}

/**
 * Loads Mediabunny lazily and registers the WASM AAC encoder when the browser
 * does not provide a native AAC encoder.
 */
function loadVideoExportModules(sampleRate = 48000, numberOfChannels = 2) {
    if (!videoExportModulesPromise) {
        videoExportModulesPromise = (async () => {
            const mediabunny = await loadMediabunny();
            const nativeAac = await mediabunny.canEncodeAudio('aac', {
                numberOfChannels,
                sampleRate,
                quality: new mediabunny.Quality({ bitrate: EXPORT_AUDIO_BITRATE }),
            });

            if (!nativeAac) {
                const { registerAacEncoder } = await import('@mediabunny/aac-encoder');
                registerAacEncoder();
            }

            return mediabunny;
        })();
    }

    return videoExportModulesPromise;
}

const clamp = (value, min = 0, max = 1) => Math.min(max, Math.max(min, value));
const easeOutCubic = (p) => 1 - Math.pow(1 - p, 3);
const easeOutExpo = (p) => (p >= 1 ? 1 : 1 - Math.pow(2, -10 * p));
const easeOutBack = (p) => {
    const c1 = 1.70158;
    const c3 = c1 + 1;

    return 1 + c3 * Math.pow(p - 1, 3) + c1 * Math.pow(p - 1, 2);
};

function ease(t, start, duration = 520, easing = easeOutCubic) {
    return easing(clamp((t - start) / duration));
}

function loadImage(url) {
    if (!url) {
        return Promise.resolve(null);
    }

    if (!imagePromises.has(url)) {
        imagePromises.set(
            url,
            new Promise((resolve) => {
                const img = new Image();
                img.decoding = 'async';
                img.onload = () => {
                    loadedImages.set(url, img);
                    resolve(img);
                };
                img.onerror = () => resolve(null);
                img.src = url;
            }),
        );
    }

    return imagePromises.get(url);
}

function createGrain() {
    const canvas = document.createElement('canvas');
    canvas.width = 180;
    canvas.height = 180;
    const ctx = canvas.getContext('2d');
    const data = ctx.createImageData(180, 180);

    for (let i = 0; i < data.data.length; i += 4) {
        const value = (Math.random() * 255) | 0;
        data.data[i] = value;
        data.data[i + 1] = value;
        data.data[i + 2] = value;
        data.data[i + 3] = (Math.random() * 24) | 0;
    }

    ctx.putImageData(data, 0, 0);

    return canvas;
}

function addGrain(ctx, alpha = 0.55) {
    if (!grainCanvas) {
        grainCanvas = createGrain();
    }

    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.fillStyle = ctx.createPattern(grainCanvas, 'repeat');
    ctx.fillRect(0, 0, W, H);
    ctx.restore();
}

function roundRect(ctx, x, y, w, h, radius) {
    const r = Math.max(0, Math.min(radius, Math.abs(w) / 2, Math.abs(h) / 2));
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
}

function setSans(ctx, weight, size) {
    ctx.font = `${weight} ${size}px ${SANS}`;
}

function setSerif(ctx, size) {
    ctx.font = `italic 400 ${size}px ${SERIF}`;
}

function applyLetterSpacing(ctx, value) {
    if ('letterSpacing' in ctx) {
        ctx.letterSpacing = value ? `${value}px` : '0px';
    }
}

function drawText(ctx, str, x, y, options = {}) {
    const {
        size = 32,
        weight = 500,
        color = C.cream,
        serif = false,
        align = 'left',
        baseline = 'alphabetic',
        letterSpacing = 0,
        alpha = 1,
    } = options;

    if (str === null || str === undefined || str === '') {
        return;
    }

    ctx.save();
    if (serif) {
        setSerif(ctx, size);
    } else {
        setSans(ctx, weight, size);
    }
    applyLetterSpacing(ctx, letterSpacing);
    ctx.fillStyle = color;
    ctx.globalAlpha *= alpha;
    ctx.textAlign = align;
    ctx.textBaseline = baseline;
    ctx.fillText(String(str), x, y);
    ctx.restore();
}

function fitSize(ctx, str, options = {}) {
    const {
        weight = 800,
        base = 180,
        min = 44,
        maxWidth = 930,
        serif = false,
        letterSpacing = 0,
    } = options;

    const text = String(str ?? '');
    let size = base;

    while (size > min) {
        if (serif) {
            setSerif(ctx, size);
        } else {
            setSans(ctx, weight, size);
        }
        applyLetterSpacing(ctx, letterSpacing);
        if (ctx.measureText(text).width <= maxWidth) {
            break;
        }
        size -= 4;
    }

    applyLetterSpacing(ctx, 0);

    return size;
}

function truncated(ctx, str, maxWidth, size, weight = 600, serif = false) {
    const text = String(str ?? '');
    if (serif) {
        setSerif(ctx, size);
    } else {
        setSans(ctx, weight, size);
    }

    if (ctx.measureText(text).width <= maxWidth) {
        return text;
    }

    let cut = text;
    while (cut.length > 1 && ctx.measureText(`${cut}…`).width > maxWidth) {
        cut = cut.slice(0, -1);
    }

    return `${cut.trimEnd()}…`;
}

function wrapLines(ctx, str, maxWidth, options = {}) {
    const { size = 36, weight = 500, serif = false } = options;
    if (serif) {
        setSerif(ctx, size);
    } else {
        setSans(ctx, weight, size);
    }

    const words = String(str ?? '').split(/\s+/).filter(Boolean);
    const lines = [];
    let line = '';

    for (const word of words) {
        const test = line ? `${line} ${word}` : word;
        if (ctx.measureText(test).width > maxWidth && line) {
            lines.push(line);
            line = word;
        } else {
            line = test;
        }
    }

    if (line) {
        lines.push(line);
    }

    return lines;
}

function withReveal(ctx, progress, fn, distance = 40) {
    if (progress <= 0) {
        return;
    }

    ctx.save();
    ctx.globalAlpha *= clamp(progress);
    ctx.translate(0, (1 - progress) * distance);
    fn();
    ctx.restore();
}

function drawCoverImage(ctx, img, x, y, w, h, radius = 0, zoom = 1) {
    ctx.save();
    roundRect(ctx, x, y, w, h, radius);
    ctx.clip();

    if (img && img.naturalWidth) {
        const scale = Math.max(w / img.naturalWidth, h / img.naturalHeight) * zoom;
        const dw = img.naturalWidth * scale;
        const dh = img.naturalHeight * scale;
        ctx.drawImage(img, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh);
    } else {
        const gradient = ctx.createLinearGradient(x, y, x + w, y + h);
        gradient.addColorStop(0, C.greenDeep);
        gradient.addColorStop(1, C.nightDeep);
        ctx.fillStyle = gradient;
        ctx.fillRect(x, y, w, h);
        ctx.fillStyle = 'rgba(198,216,175,0.2)';
        ctx.beginPath();
        ctx.arc(x + w * 0.66, y + h * 0.32, Math.min(w, h) * 0.22, 0, Math.PI * 2);
        ctx.fill();
        ctx.strokeStyle = 'rgba(255,249,236,0.16)';
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.arc(x + w * 0.66, y + h * 0.32, Math.min(w, h) * 0.36, 0, Math.PI * 2);
        ctx.stroke();
    }

    ctx.restore();
}

function drawPhotoCard(ctx, img, cx, cy, w, h, angle, progress, options = {}) {
    if (progress <= 0) {
        return;
    }

    const settle = easeOutCubic(progress);
    ctx.save();
    ctx.globalAlpha *= clamp(progress * 1.35);
    ctx.translate(cx, cy + (1 - settle) * 130);
    ctx.rotate(angle + (1 - settle) * (options.tilt ?? 0.08));
    const scale = 0.94 + settle * 0.06;
    ctx.scale(scale, scale);

    ctx.save();
    ctx.shadowColor = 'rgba(0,0,0,0.32)';
    ctx.shadowBlur = 60;
    ctx.shadowOffsetY = 32;
    roundRect(ctx, -w / 2, -h / 2, w, h, 20);
    ctx.fillStyle = options.frame || C.cream;
    ctx.fill();
    ctx.restore();

    const pad = options.pad ?? 16;
    drawCoverImage(ctx, img, -w / 2 + pad, -h / 2 + pad, w - pad * 2, h - pad * 2, 10);

    ctx.restore();
}

function drawLogo(ctx, images, onDark, x, y, height, alpha = 1) {
    const url = onDark ? '/app-logo-dark.png' : '/app-logo.png';
    const img = images.get(url);

    ctx.save();
    ctx.globalAlpha *= alpha;

    if (img && img.naturalWidth) {
        const width = img.naturalWidth * (height / img.naturalHeight);
        ctx.drawImage(img, x, y, width, height);
    } else {
        drawText(ctx, 'picstome', x, y + height * 0.85, {
            size: height * 0.86,
            weight: 800,
            color: onDark ? C.cream : C.green,
            letterSpacing: -2,
        });
    }

    ctx.restore();
}

function drawSpark(ctx, cx, cy, radius, color, alpha = 1, rotation = 0) {
    ctx.save();
    ctx.translate(cx, cy);
    ctx.rotate(rotation);
    ctx.globalAlpha *= alpha;
    ctx.fillStyle = color;
    ctx.beginPath();

    for (let i = 0; i < 8; i++) {
        const angle = (Math.PI / 4) * i - Math.PI / 2;
        const r = i % 2 === 0 ? radius : radius * 0.28;
        const x = Math.cos(angle) * r;
        const y = Math.sin(angle) * r;

        if (i === 0) {
            ctx.moveTo(x, y);
        } else {
            ctx.lineTo(x, y);
        }
    }

    ctx.closePath();
    ctx.fill();
    ctx.restore();
}

function heartPath(ctx, cx, cy, size) {
    ctx.save();
    ctx.translate(cx, cy);
    const scale = size / 24;
    ctx.scale(scale, scale);
    ctx.translate(-12, -12);
    ctx.beginPath();
    ctx.moveTo(12, 21.35);
    ctx.bezierCurveTo(12, 21.35, 2.25, 15.4, 2.25, 8.25);
    ctx.bezierCurveTo(2.25, 5.765, 4.35, 3.75, 6.94, 3.75);
    ctx.bezierCurveTo(8.87, 3.75, 10.54, 4.876, 11.25, 6.483);
    ctx.bezierCurveTo(11.96, 4.876, 13.63, 3.75, 15.56, 3.75);
    ctx.bezierCurveTo(18.15, 3.75, 20.25, 5.765, 20.25, 8.25);
    ctx.bezierCurveTo(20.25, 15.4, 12, 21.35, 12, 21.35);
    ctx.closePath();
    ctx.restore();
}

function formatNumber(locale, value) {
    return new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(Math.round(value));
}

function drawProgress(ctx, slides, index, elapsed) {
    const total = slides.length;
    if (total === 0) {
        return;
    }

    const theme = slides[index]?.theme || 'night';
    const light = theme === 'cream' || theme === 'sage';
    const padX = 62;
    const gap = 12;
    const segW = (W - padX * 2 - gap * (total - 1)) / total;
    const y = 62;
    const h = 7;

    ctx.save();
    applyLetterSpacing(ctx, 0);

    for (let i = 0; i < total; i++) {
        const x = padX + i * (segW + gap);
        roundRect(ctx, x, y, segW, h, h / 2);
        ctx.fillStyle = light ? 'rgba(50,47,48,0.16)' : 'rgba(255,249,236,0.28)';
        ctx.fill();

        let progress = 0;
        if (i < index) {
            progress = 1;
        } else if (i === index) {
            progress = clamp(elapsed / Math.max(1, Number(slides[i].duration) || 4200));
        }

        if (progress > 0) {
            const width = Math.max(h, segW * progress);
            roundRect(ctx, x, y, width, h, h / 2);
            ctx.fillStyle = light ? C.green : C.cream;
            ctx.fill();
        }
    }

    ctx.restore();
}

function drawCover(ctx, slide, t, duration, images) {
    const img = slide.photo ? images.get(slide.photo) : null;

    if (img) {
        const zoom = 1.02 + 0.06 * clamp(t / duration);
        drawCoverImage(ctx, img, 0, 0, W, H, 0, zoom);
        const gradient = ctx.createLinearGradient(0, 0, 0, H);
        gradient.addColorStop(0, 'rgba(22,30,27,0.7)');
        gradient.addColorStop(0.3, 'rgba(22,30,27,0.16)');
        gradient.addColorStop(0.56, 'rgba(22,30,27,0.52)');
        gradient.addColorStop(1, 'rgba(22,30,27,0.97)');
        ctx.fillStyle = gradient;
        ctx.fillRect(0, 0, W, H);
    } else {
        ctx.fillStyle = C.nightDeep;
        ctx.fillRect(0, 0, W, H);

        const glow = ctx.createRadialGradient(820, 380, 40, 820, 380, 920);
        glow.addColorStop(0, 'rgba(49,109,97,0.92)');
        glow.addColorStop(0.55, 'rgba(39,86,76,0.4)');
        glow.addColorStop(1, 'rgba(22,30,27,0)');
        ctx.fillStyle = glow;
        ctx.fillRect(0, 0, W, H);

        ctx.save();
        ctx.globalAlpha = 0.12;
        drawText(ctx, slide.year, W - 10, 820, {
            serif: true,
            size: 560,
            color: C.sage,
            align: 'right',
        });
        ctx.restore();

        ctx.save();
        ctx.strokeStyle = 'rgba(255,249,236,0.13)';
        ctx.lineWidth = 3;
        for (const radius of [240, 380, 520]) {
            ctx.beginPath();
            ctx.arc(820, 440, radius, 0, Math.PI * 2);
            ctx.stroke();
        }
        ctx.fillStyle = C.coral;
        ctx.beginPath();
        ctx.arc(820, 440, 36, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    }

    addGrain(ctx, 0.55);

    withReveal(ctx, ease(t, 80, 600), () => drawLogo(ctx, images, true, 76, 142, 78), 20);

    withReveal(
        ctx,
        ease(t, 160, 560),
        () =>
            drawText(ctx, slide.kicker.toUpperCase(), W - 76, 190, {
                size: 23,
                weight: 600,
                color: C.sage,
                align: 'right',
                letterSpacing: 3,
                alpha: 0.85,
            }),
        20,
    );

    const eyebrowY = 1130;
    withReveal(
        ctx,
        ease(t, 260, 580),
        () =>
            drawText(ctx, slide.greeting.toUpperCase(), 76, eyebrowY, {
                size: 28,
                weight: 600,
                color: C.sage,
                letterSpacing: 5,
                alpha: 0.92,
            }),
        28,
    );

    const line1Size = fitSize(ctx, slide.title_line1, { weight: 800, base: 178, min: 96, maxWidth: 930, letterSpacing: -6 });
    const line1Base = eyebrowY + 185;
    withReveal(
        ctx,
        ease(t, 370, 760, easeOutExpo),
        () => drawText(ctx, slide.title_line1, 70, line1Base, { size: line1Size, weight: 800, color: C.cream, letterSpacing: -6 }),
        64,
    );

    const line2Size = fitSize(ctx, slide.title_line2, { serif: true, base: 170, min: 96, maxWidth: 930 });
    const line2Base = line1Base + line2Size * 1.04;
    withReveal(
        ctx,
        ease(t, 500, 760, easeOutExpo),
        () => drawText(ctx, slide.title_line2, 70, line2Base, { serif: true, size: line2Size, color: C.sage }),
        64,
    );

    const ruleProgress = ease(t, 710, 520);
    ctx.save();
    ctx.globalAlpha = 0.22 * ruleProgress;
    ctx.fillStyle = C.cream;
    ctx.fillRect(76, 1585, 928 * ruleProgress, 2);
    ctx.restore();

    const studio = truncated(ctx, slide.studio, 760, 38, 600);
    withReveal(ctx, ease(t, 790, 550), () => drawText(ctx, studio, 76, 1652, { size: 38, weight: 600, color: C.cream }), 20);

    withReveal(
        ctx,
        ease(t, 870, 550),
        () => {
            drawText(ctx, slide.member_since, 76, 1716, { size: 27, weight: 500, color: C.cream, alpha: 0.72 });
            setSans(ctx, 500, 27);
            const width = ctx.measureText(slide.member_since).width;
            drawText(ctx, '·', 76 + width + 20, 1716, { size: 27, weight: 500, color: C.cream, alpha: 0.35 });
            drawText(ctx, slide.days_together, 76 + width + 46, 1716, { size: 27, weight: 500, color: C.cream, alpha: 0.72 });
        },
        20,
    );
}

function drawBeginning(ctx, slide, t, duration, images) {
    ctx.fillStyle = C.green;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(880, 240, 20, 880, 240, 900);
    glow.addColorStop(0, 'rgba(198,216,175,0.4)');
    glow.addColorStop(0.55, 'rgba(49,109,97,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    const bottom = ctx.createLinearGradient(0, H * 0.55, 0, H);
    bottom.addColorStop(0, 'rgba(39,86,76,0)');
    bottom.addColorStop(1, 'rgba(39,86,76,0.75)');
    ctx.fillStyle = bottom;
    ctx.fillRect(0, 0, W, H);

    ctx.save();
    ctx.globalAlpha = 0.1;
    drawText(ctx, slide.year, W + 40, 1100, { serif: true, size: 720, color: C.sage, align: 'right' });
    ctx.restore();

    addGrain(ctx, 0.55);

    withReveal(ctx, ease(t, 80, 600), () => drawLogo(ctx, images, true, 76, 142, 78), 20);
    withReveal(
        ctx,
        ease(t, 180, 560),
        () =>
            drawText(ctx, slide.kicker.toUpperCase(), 76, 470, {
                size: 25,
                weight: 600,
                color: C.sage,
                letterSpacing: 4,
                alpha: 0.9,
            }),
        24,
    );

    withReveal(ctx, ease(t, 300, 700, easeOutExpo), () => drawText(ctx, slide.year, 68, 880, { serif: true, size: 290, color: C.sage }), 50);

    const line1Size = fitSize(ctx, slide.title_line1, { weight: 800, base: 132, min: 72, maxWidth: 930, letterSpacing: -4 });
    withReveal(
        ctx,
        ease(t, 430, 700, easeOutExpo),
        () => drawText(ctx, slide.title_line1, 72, 1110, { size: line1Size, weight: 800, color: C.cream, letterSpacing: -4 }),
        48,
    );

    const line2Size = fitSize(ctx, slide.title_line2, { serif: true, base: 126, min: 70, maxWidth: 930 });
    withReveal(
        ctx,
        ease(t, 560, 700, easeOutExpo),
        () => drawText(ctx, slide.title_line2, 72, 1250, { serif: true, size: line2Size, color: C.cream }),
        48,
    );

    const lines = wrapLines(ctx, slide.body, 900, { size: 36, weight: 500 });
    withReveal(
        ctx,
        ease(t, 700, 600),
        () => {
            lines.slice(0, 4).forEach((line, i) => {
                drawText(ctx, line, 76, 1385 + i * 52, { size: 36, weight: 500, color: C.cream, alpha: 0.82 });
            });
        },
        30,
    );

    const ruleProgress = ease(t, 880, 500);
    ctx.save();
    ctx.globalAlpha = 0.24 * ruleProgress;
    ctx.fillStyle = C.cream;
    ctx.fillRect(76, 1660, 928 * ruleProgress, 2);
    ctx.restore();

    withReveal(
        ctx,
        ease(t, 940, 550),
        () => {
            drawText(ctx, slide.member_since, 76, 1732, { size: 30, weight: 500, color: C.cream, alpha: 0.82 });
            const studio = truncated(ctx, slide.studio, 800, 28, 500);
            drawText(ctx, studio, 76, 1784, { size: 28, weight: 500, color: C.cream, alpha: 0.6 });
        },
        20,
    );
}

function drawPhotos(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.cream;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(880, 220, 30, 880, 220, 760);
    glow.addColorStop(0, 'rgba(198,216,175,0.55)');
    glow.addColorStop(1, 'rgba(255,249,236,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.45);

    withReveal(
        ctx,
        ease(t, 80, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 190, {
                size: 25,
                weight: 600,
                color: C.ink,
                letterSpacing: 4,
                alpha: 0.62,
            }),
        20,
    );

    const sparkProgress = ease(t, 180, 700, easeOutBack);
    if (sparkProgress > 0) {
        drawSpark(ctx, 928, 336, 46 * sparkProgress, C.coral, 0.95, 0.2 + (t / duration) * 0.6);
    }

    const numberProgress = ease(t, 260, 1350, easeOutExpo);
    const shownNumber = formatNumber(config.locale, Number(slide.count) * numberProgress);
    const numberSize = fitSize(ctx, slide.formatted, { weight: 800, base: 310, min: 120, maxWidth: 930, letterSpacing: -10 });
    withReveal(
        ctx,
        ease(t, 220, 520),
        () => drawText(ctx, shownNumber, 66, 760, { size: numberSize, weight: 800, color: C.ink, letterSpacing: -10 }),
        40,
    );

    const unitSize = fitSize(ctx, slide.unit, { serif: true, base: 156, min: 80, maxWidth: 920 });
    withReveal(
        ctx,
        ease(t, 360, 620, easeOutExpo),
        () => drawText(ctx, slide.unit, 70, 760 + unitSize * 1.02, { serif: true, size: unitSize, color: C.green }),
        44,
    );

    withReveal(
        ctx,
        ease(t, 500, 520),
        () => {
            const subtitle = truncated(ctx, slide.subtitle, 900, 36, 500);
            drawText(ctx, subtitle, 76, 1010, { size: 36, weight: 500, color: C.ink, alpha: 0.6 });
        },
        24,
    );

    const photos = slide.photos ?? [];
    const cards = [
        { cx: 308, cy: 1408, w: 356, h: 470, angle: -0.13, delay: 640, tilt: 0.1 },
        { cx: 776, cy: 1360, w: 340, h: 452, angle: 0.11, delay: 790, tilt: -0.09 },
        { cx: 540, cy: 1610, w: 372, h: 486, angle: -0.035, delay: 940, tilt: 0.06 },
    ];

    cards.forEach((card, i) => {
        const url = photos[i];
        const img = url ? images.get(url) : null;
        drawPhotoCard(ctx, img, card.cx, card.cy, card.w, card.h, card.angle, ease(t, card.delay, 760), {
            tilt: card.tilt,
        });
    });
}

function drawMonths(ctx, slide, t, duration, images) {
    ctx.fillStyle = C.greenDeep;
    ctx.fillRect(0, 0, W, H);

    const gradient = ctx.createLinearGradient(0, 0, W, H);
    gradient.addColorStop(0, 'rgba(49,109,97,0.92)');
    gradient.addColorStop(0.55, 'rgba(39,86,76,0.35)');
    gradient.addColorStop(1, 'rgba(22,30,27,0.55)');
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(180, 180, 30, 180, 180, 820);
    glow.addColorStop(0, 'rgba(198,216,175,0.35)');
    glow.addColorStop(1, 'rgba(198,216,175,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.5);

    withReveal(
        ctx,
        ease(t, 80, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 190, {
                size: 25,
                weight: 600,
                color: C.sage,
                letterSpacing: 4,
                alpha: 0.88,
            }),
        20,
    );

    withReveal(
        ctx,
        ease(t, 170, 560),
        () => {
            const size = fitSize(ctx, slide.title_line1, { weight: 700, base: 72, min: 48, maxWidth: 930 });
            drawText(ctx, slide.title_line1, 76, 286, { size, weight: 700, color: C.cream });
        },
        30,
    );

    withReveal(
        ctx,
        ease(t, 270, 680, easeOutExpo),
        () => {
            const size = fitSize(ctx, slide.title_line2, { serif: true, base: 98, min: 56, maxWidth: 930 });
            drawText(ctx, slide.title_line2, 74, 392, { serif: true, size, color: C.sage });
        },
        36,
    );

    const monthSize = fitSize(ctx, slide.month_name, { serif: true, base: 226, min: 110, maxWidth: 860 });
    withReveal(
        ctx,
        ease(t, 380, 760, easeOutExpo),
        () => drawText(ctx, slide.month_name, 66, 700, { serif: true, size: monthSize, color: C.cream }),
        54,
    );

    const sparkProgress = ease(t, 500, 700, easeOutBack);
    if (sparkProgress > 0 && monthSize < 220) {
        drawSpark(ctx, 936, 560, 34 * sparkProgress, C.coral, 0.95, 0.3 + (t / duration) * 0.5);
    }

    withReveal(
        ctx,
        ease(t, 520, 560),
        () => {
            const footnoteSize = fitSize(ctx, slide.footnote, { weight: 500, base: 36, min: 26, maxWidth: 930 });
            drawText(ctx, slide.footnote, 76, 792, { size: footnoteSize, weight: 500, color: C.sage, alpha: 0.92 });
        },
        24,
    );

    const months = slide.months ?? [];
    const max = Math.max(1, ...months.map((month) => Number(month.count) || 0));
    const baseY = 1688;
    const maxBarHeight = 640;
    const left = 75;
    const chartWidth = 930;
    const gap = 12;
    const barW = (chartWidth - gap * 11) / 12;
    const topMonth = Number(slide.top_month);

    months.forEach((month, i) => {
        const x = left + i * (barW + gap);
        const count = Number(month.count) || 0;
        const progress = ease(t, 560 + i * 55, 780, easeOutCubic);
        const targetHeight = count > 0 ? Math.max(26, (count / max) * maxBarHeight) : 14;
        const height = targetHeight * progress;
        const y = baseY - height;
        const isTop = Number(month.number) === topMonth;

        roundRect(ctx, x, y, barW, Math.max(height, 4), 12);
        if (isTop) {
            ctx.fillStyle = C.coral;
        } else if (count > 0) {
            ctx.fillStyle = 'rgba(255,249,236,0.6)';
        } else {
            ctx.fillStyle = 'rgba(255,249,236,0.16)';
        }
        ctx.fill();

        if (isTop && progress > 0.55) {
            ctx.save();
            ctx.globalAlpha = (progress - 0.55) / 0.45;
            drawText(ctx, month.formatted, x + barW / 2, y - 16, {
                size: 25,
                weight: 700,
                color: C.cream,
                align: 'center',
            });
            ctx.restore();
        }

        drawText(ctx, month.short.toUpperCase(), x + barW / 2, 1750, {
            size: 21,
            weight: 600,
            color: isTop ? C.cream : C.sage,
            align: 'center',
            alpha: isTop ? 1 : count > 0 ? 0.75 : 0.35,
            letterSpacing: 1,
        });
    });
}

function drawSelected(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.ink;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(900, 760, 30, 900, 760, 820);
    glow.addColorStop(0, 'rgba(238,105,88,0.34)');
    glow.addColorStop(0.6, 'rgba(238,105,88,0.08)');
    glow.addColorStop(1, 'rgba(50,47,48,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.5);

    const heartIn = ease(t, 140, 760, easeOutBack);
    if (heartIn > 0) {
        ctx.save();
        ctx.translate(812, 470);
        ctx.rotate(0.14);
        const pulse = heartIn > 0.98 ? 1 + Math.sin((t - 900) / 420) * 0.015 : heartIn;
        ctx.scale(pulse, pulse);
        ctx.globalAlpha = 0.96;
        ctx.fillStyle = C.coral;
        heartPath(ctx, 0, 0, 290);
        ctx.fill();
        ctx.restore();
        drawSpark(ctx, 952, 264, 30 * clamp(heartIn), C.sage, 0.85, 0.2);
    }

    withReveal(
        ctx,
        ease(t, 90, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 190, {
                size: 25,
                weight: 600,
                color: C.coral,
                letterSpacing: 4,
                alpha: 0.95,
            }),
        20,
    );

    const numberProgress = ease(t, 260, 1350, easeOutExpo);
    const shownNumber = formatNumber(config.locale, Number(slide.count) * numberProgress);
    const numberSize = fitSize(ctx, slide.formatted, { weight: 800, base: 320, min: 130, maxWidth: 760, letterSpacing: -10 });
    withReveal(
        ctx,
        ease(t, 230, 520),
        () => drawText(ctx, shownNumber, 66, 800, { size: numberSize, weight: 800, color: C.cream, letterSpacing: -10 }),
        42,
    );

    const unitSize = fitSize(ctx, slide.unit, { serif: true, base: 156, min: 80, maxWidth: 920 });
    withReveal(
        ctx,
        ease(t, 380, 640, easeOutExpo),
        () => drawText(ctx, slide.unit, 70, 800 + unitSize * 1.02, { serif: true, size: unitSize, color: C.coral }),
        46,
    );

    const lines = wrapLines(ctx, slide.body, 760, { size: 38, weight: 500 });
    withReveal(
        ctx,
        ease(t, 540, 560),
        () => {
            lines.slice(0, 3).forEach((line, i) => {
                drawText(ctx, line, 76, 1060 + i * 54, { size: 38, weight: 500, color: C.cream, alpha: 0.76 });
            });
        },
        26,
    );

    const photos = slide.photos ?? [];
    if (photos.length >= 2) {
        drawPhotoCard(ctx, images.get(photos[0]), 312, 1456, 356, 466, -0.12, ease(t, 680, 760), {
            frame: C.cream,
            tilt: 0.08,
        });
        drawPhotoCard(ctx, images.get(photos[1]), 752, 1512, 356, 466, 0.09, ease(t, 840, 760), {
            frame: C.cream,
            tilt: -0.08,
        });
    } else if (photos.length === 1) {
        drawPhotoCard(ctx, images.get(photos[0]), 540, 1500, 430, 566, -0.04, ease(t, 720, 800), {
            frame: C.cream,
            tilt: 0.06,
        });
    } else {
        const cardIn = ease(t, 700, 800);
        if (cardIn > 0) {
            drawPhotoCard(ctx, null, 540, 1500, 430, 566, -0.04, cardIn, { frame: C.cream, tilt: 0.06 });
            ctx.save();
            ctx.translate(540, 1480);
            const scale = easeOutBack(clamp(cardIn));
            ctx.scale(scale, scale);
            ctx.fillStyle = C.coral;
            heartPath(ctx, 0, 0, 120);
            ctx.fill();
            ctx.restore();
        }
    }
}

function drawStudio(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.sageSoft;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(160, 160, 30, 160, 160, 900);
    glow.addColorStop(0, 'rgba(255,255,255,0.85)');
    glow.addColorStop(1, 'rgba(238,244,230,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.4);

    withReveal(
        ctx,
        ease(t, 80, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 190, {
                size: 25,
                weight: 600,
                color: C.greenDeep,
                letterSpacing: 4,
                alpha: 0.72,
            }),
        20,
    );

    withReveal(
        ctx,
        ease(t, 170, 560),
        () => {
            const size = fitSize(ctx, slide.title_line1, { weight: 700, base: 86, min: 54, maxWidth: 930 });
            drawText(ctx, slide.title_line1, 76, 308, { size, weight: 700, color: C.ink });
        },
        30,
    );

    withReveal(
        ctx,
        ease(t, 280, 660, easeOutExpo),
        () => {
            const size = fitSize(ctx, slide.title_line2, { serif: true, base: 100, min: 58, maxWidth: 930 });
            drawText(ctx, slide.title_line2, 74, 424, { serif: true, size, color: C.greenDeep });
        },
        36,
    );

    const stats = slide.stats ?? [];
    const count = stats.length;
    if (count === 0) {
        return;
    }

    const rowHeight = count >= 4 ? 208 : count === 3 ? 236 : 264;
    const totalHeight = rowHeight * count;
    const startY = 600 + Math.max(0, (1120 - totalHeight) / 2);
    const lineColor = 'rgba(50,47,48,0.16)';

    stats.forEach((stat, i) => {
        const yTop = startY + i * rowHeight;
        const progress = ease(t, 430 + i * 140, 620);

        ctx.save();
        ctx.globalAlpha = progress;
        ctx.translate(0, (1 - progress) * 34);

        ctx.fillStyle = lineColor;
        ctx.fillRect(76, yTop, 928, 2);

        drawText(ctx, String(i + 1).padStart(2, '0'), 76, yTop + 56, {
            size: 24,
            weight: 600,
            color: C.greenDeep,
            alpha: 0.55,
            letterSpacing: 2,
        });
        drawText(ctx, stat.label, 76, yTop + 112, { size: 42, weight: 600, color: C.ink });
        if (stat.hint) {
            drawText(ctx, stat.hint, 76, yTop + 158, { size: 27, weight: 500, color: C.ink, alpha: 0.55 });
        }

        const numberProgress = ease(t, 480 + i * 140, 1150, easeOutExpo);
        const shown = formatNumber(config.locale, Number(stat.count) * numberProgress);
        const numberSize = fitSize(ctx, stat.formatted, { weight: 800, base: 150, min: 70, maxWidth: 430 });
        drawText(ctx, shown, 1004, yTop + rowHeight * 0.68, {
            size: numberSize,
            weight: 800,
            color: C.ink,
            align: 'right',
            letterSpacing: -4,
        });

        ctx.restore();
    });

    const bottomProgress = ease(t, 430 + count * 140, 620);
    ctx.save();
    ctx.globalAlpha = bottomProgress;
    ctx.fillStyle = lineColor;
    ctx.fillRect(76, startY + totalHeight, 928, 2);
    ctx.restore();
}

function drawGalleries(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.sageSoft;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(160, 160, 30, 160, 160, 900);
    glow.addColorStop(0, 'rgba(255,255,255,0.85)');
    glow.addColorStop(1, 'rgba(238,244,230,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.4);

    withReveal(
        ctx,
        ease(t, 80, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 190, {
                size: 25,
                weight: 600,
                color: C.greenDeep,
                letterSpacing: 4,
                alpha: 0.72,
            }),
        20,
    );

    const numberProgress = ease(t, 260, 1350, easeOutExpo);
    const shownNumber = formatNumber(config.locale, Number(slide.count) * numberProgress);
    const numberSize = fitSize(ctx, slide.formatted, { weight: 800, base: 310, min: 120, maxWidth: 930, letterSpacing: -10 });
    withReveal(
        ctx,
        ease(t, 220, 520),
        () => drawText(ctx, shownNumber, 66, 760, { size: numberSize, weight: 800, color: C.ink, letterSpacing: -10 }),
        40,
    );

    const unitSize = fitSize(ctx, slide.unit, { serif: true, base: 144, min: 72, maxWidth: 920 });
    withReveal(
        ctx,
        ease(t, 360, 620, easeOutExpo),
        () => drawText(ctx, slide.unit, 70, 760 + unitSize * 1.02, { serif: true, size: unitSize, color: C.green }),
        44,
    );

    withReveal(
        ctx,
        ease(t, 490, 520),
        () => {
            const subtitle = truncated(ctx, slide.subtitle, 900, 36, 500);
            drawText(ctx, subtitle, 76, 1010, { size: 36, weight: 500, color: C.ink, alpha: 0.62 });
        },
        24,
    );

    const names = Array.isArray(slide.names) ? slide.names.slice(0, 3) : [];
    if (names.length > 0) {
        const cardHeight = 108;
        const gap = 18;
        const total = names.length * cardHeight + (names.length - 1) * gap;
        const startY = 1160 + Math.max(0, (600 - total) / 2);

        names.forEach((name, i) => {
            const y = startY + i * (cardHeight + gap);
            const progress = ease(t, 620 + i * 130, 620);
            if (progress <= 0) {
                return;
            }

            ctx.save();
            ctx.globalAlpha = progress;
            ctx.translate(0, (1 - progress) * 34);

            roundRect(ctx, 76, y, 928, cardHeight, 20);
            ctx.fillStyle = 'rgba(255,255,255,0.55)';
            ctx.fill();
            ctx.strokeStyle = 'rgba(50,47,48,0.14)';
            ctx.lineWidth = 2;
            ctx.stroke();

            drawText(ctx, String(i + 1).padStart(2, '0'), 112, y + 64, {
                size: 24,
                weight: 600,
                color: C.greenDeep,
                alpha: 0.65,
                letterSpacing: 2,
            });

            const cleanName = truncated(ctx, name, 700, 31, 600);
            drawText(ctx, cleanName, 190, y + 66, { size: 31, weight: 600, color: C.ink });

            ctx.save();
            ctx.strokeStyle = 'rgba(39,86,76,0.55)';
            ctx.lineWidth = 4;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            const arrowX = 952;
            const arrowY = y + cardHeight / 2;
            ctx.beginPath();
            ctx.moveTo(arrowX - 16, arrowY + 16);
            ctx.lineTo(arrowX + 12, arrowY - 12);
            ctx.moveTo(arrowX - 8, arrowY - 12);
            ctx.lineTo(arrowX + 12, arrowY - 12);
            ctx.lineTo(arrowX + 12, arrowY + 8);
            ctx.stroke();
            ctx.restore();

            ctx.restore();
        });
    }
}

function drawWork(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.nightDeep;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(900, 260, 30, 900, 260, 880);
    glow.addColorStop(0, 'rgba(49,109,97,0.72)');
    glow.addColorStop(1, 'rgba(22,30,27,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.5);

    withReveal(
        ctx,
        ease(t, 80, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 190, {
                size: 25,
                weight: 600,
                color: C.sage,
                letterSpacing: 4,
                alpha: 0.85,
            }),
        20,
    );

    withReveal(
        ctx,
        ease(t, 170, 560),
        () => {
            const size = fitSize(ctx, slide.title_line1, { weight: 700, base: 84, min: 52, maxWidth: 930 });
            drawText(ctx, slide.title_line1, 76, 308, { size, weight: 700, color: C.cream });
        },
        30,
    );

    withReveal(
        ctx,
        ease(t, 280, 660, easeOutExpo),
        () => {
            const size = fitSize(ctx, slide.title_line2, { serif: true, base: 100, min: 56, maxWidth: 930 });
            drawText(ctx, slide.title_line2, 74, 424, { serif: true, size, color: C.sage });
        },
        36,
    );

    const stats = Array.isArray(slide.stats) ? slide.stats : [];
    const count = stats.length;
    if (count === 0) {
        return;
    }

    const gap = 28;
    const left = 76;
    const areaWidth = 928;
    const top = 640;
    const bottom = 1770;
    const availableHeight = bottom - top;
    const columns = count === 1 ? 1 : 2;
    const tileWidth = columns === 1 ? areaWidth : (areaWidth - gap) / 2;
    const rows = Math.ceil(count / columns);
    const tileHeight = count === 1 ? 480 : count === 2 ? 430 : (availableHeight - gap) / 2;
    const totalHeight = rows * tileHeight + (rows - 1) * gap;
    const startY = top + Math.max(0, (availableHeight - totalHeight) / 2);

    stats.forEach((stat, i) => {
        const column = i % 2;
        const row = Math.floor(i / 2);
        const isWide = count === 3 && i === 2;
        const x = left + (isWide ? 0 : column * (tileWidth + gap));
        const width = isWide ? areaWidth : tileWidth;
        const y = startY + row * (tileHeight + gap);
        const progress = ease(t, 380 + i * 150, 640);

        ctx.save();
        ctx.globalAlpha = progress;
        ctx.translate(0, (1 - progress) * 38);

        roundRect(ctx, x, y, width, tileHeight, 26);
        ctx.fillStyle = 'rgba(255,249,236,0.045)';
        ctx.fill();
        ctx.strokeStyle = 'rgba(255,249,236,0.14)';
        ctx.lineWidth = 2;
        ctx.stroke();

        drawText(ctx, String(i + 1).padStart(2, '0'), x + 38, y + 62, {
            size: 24,
            weight: 600,
            color: C.sage,
            alpha: 0.65,
            letterSpacing: 2,
        });

        const numberProgress = ease(t, 460 + i * 150, 1150, easeOutExpo);
        const shown = formatNumber(config.locale, Number(stat.count) * numberProgress);
        const numberSize = fitSize(ctx, stat.formatted, {
            weight: 800,
            base: count === 1 ? 156 : 132,
            min: 70,
            maxWidth: width - 76,
            letterSpacing: -4,
        });
        const numberY = y + tileHeight - 46;
        const labelY = numberY - numberSize * 0.98 - 26;

        drawText(ctx, stat.label, x + 38, labelY, {
            size: 36,
            weight: 600,
            color: C.cream,
            alpha: 0.82,
        });

        drawText(ctx, shown, x + 38, numberY, {
            size: numberSize,
            weight: 800,
            color: C.cream,
            letterSpacing: -4,
        });

        ctx.restore();
    });
}

function drawFinale(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.cream;
    ctx.fillRect(0, 0, W, H);

    const glow = ctx.createRadialGradient(140, 1820, 30, 140, 1820, 920);
    glow.addColorStop(0, 'rgba(198,216,175,0.5)');
    glow.addColorStop(1, 'rgba(255,249,236,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(0, 0, W, H);

    addGrain(ctx, 0.42);

    withReveal(ctx, ease(t, 80, 560), () => drawLogo(ctx, images, false, 76, 140, 72), 16);

    withReveal(
        ctx,
        ease(t, 180, 520),
        () =>
            drawText(ctx, slide.eyebrow.toUpperCase(), 76, 332, {
                size: 25,
                weight: 600,
                color: C.greenDeep,
                letterSpacing: 4,
                alpha: 0.72,
            }),
        20,
    );

    const yearSize = fitSize(ctx, slide.year, { weight: 800, base: 252, min: 140, maxWidth: 840, letterSpacing: -10 });
    withReveal(
        ctx,
        ease(t, 260, 760, easeOutExpo),
        () => drawText(ctx, slide.year, 68, 590, { size: yearSize, weight: 800, color: C.green, letterSpacing: -10 }),
        50,
    );

    const sparkProgress = ease(t, 340, 700, easeOutBack);
    if (sparkProgress > 0) {
        drawSpark(ctx, 936, 404, 36 * sparkProgress, C.coral, 0.95, 0.25 + (t / duration) * 0.4);
    }

    withReveal(
        ctx,
        ease(t, 420, 680, easeOutExpo),
        () => {
            const size = fitSize(ctx, slide.title_serif, { serif: true, base: 112, min: 62, maxWidth: 930 });
            drawText(ctx, slide.title_serif, 70, 724, { serif: true, size, color: C.ink });
        },
        40,
    );

    const items = slide.summary ?? [];
    const startY = 846;
    const rows = Math.ceil(items.length / 2);
    const rowHeight = 148;
    const colWidth = 446;
    const colGap = 36;
    const lineColor = 'rgba(50,47,48,0.15)';

    items.forEach((item, i) => {
        const col = i % 2;
        const row = Math.floor(i / 2);
        const x = 76 + col * (colWidth + colGap);
        const yTop = startY + row * rowHeight;
        const progress = ease(t, 640 + i * 85, 540);

        ctx.save();
        ctx.globalAlpha = progress;
        ctx.translate(0, (1 - progress) * 22);

        ctx.fillStyle = lineColor;
        ctx.fillRect(x, yTop, colWidth, 2);

        const labelSize = fitSize(ctx, item.label, { weight: 600, base: 22, min: 15, maxWidth: colWidth, letterSpacing: 1.5 });
        drawText(ctx, item.label.toUpperCase(), x, yTop + 43, {
            size: labelSize,
            weight: 600,
            color: C.ink,
            alpha: 0.55,
            letterSpacing: 1.5,
        });

        if (item.count !== null && item.count !== undefined) {
            const numberProgress = ease(t, 680 + i * 85, 1150, easeOutExpo);
            const shown = formatNumber(config.locale, Number(item.count) * numberProgress);
            const size = fitSize(ctx, item.value, { weight: 700, base: 66, min: 34, maxWidth: colWidth, letterSpacing: -2 });
            drawText(ctx, shown, x, yTop + 114, { size, weight: 700, color: C.ink, letterSpacing: -2 });
        } else {
            const size = fitSize(ctx, item.value, { weight: 600, base: 44, min: 24, maxWidth: colWidth });
            drawText(ctx, item.value, x, yTop + 108, { size, weight: 600, color: C.ink });
        }

        ctx.restore();
    });

    const gridProgress = ease(t, 760, 560);
    ctx.save();
    ctx.globalAlpha = gridProgress;
    ctx.fillStyle = lineColor;
    ctx.fillRect(76, startY + rows * rowHeight, 928, 2);
    ctx.restore();

    const gridEnd = startY + rows * rowHeight;
    let noteY = gridEnd + 240;

    if (slide.thank_you) {
        const thanksProgress = ease(t, 900, 620);
        const thanksSize = 96;
        const thanksLines = wrapLines(ctx, slide.thank_you, 760, { serif: true, size: thanksSize }).slice(0, 3);
        const thanksTop = gridEnd + 160;
        noteY = thanksTop + thanksLines.length * thanksSize * 1.02 + 42;

        withReveal(
            ctx,
            thanksProgress,
            () => {
                thanksLines.forEach((line, lineIndex) => {
                    drawText(ctx, line, 70, thanksTop + lineIndex * thanksSize * 1.02, {
                        serif: true,
                        size: thanksSize,
                        color: C.greenDeep,
                    });
                });
            },
            30,
        );
    }

    if (slide.note) {
        const noteProgress = ease(t, 1020, 560);
        withReveal(
            ctx,
            noteProgress,
            () => {
                const noteSize = fitSize(ctx, slide.note, { serif: true, base: 48, min: 30, maxWidth: 930 });
                drawText(ctx, slide.note, 74, noteY, {
                    serif: true,
                    size: noteSize,
                    color: C.ink,
                    alpha: 0.58,
                });
            },
            24,
        );
    }

    const footerProgress = ease(t, 1120, 640);
    ctx.save();
    ctx.globalAlpha = footerProgress;
    ctx.fillStyle = 'rgba(50,47,48,0.16)';
    ctx.fillRect(76, 1648, 928, 2);

    const name = truncated(ctx, slide.name, 640, 38, 600);
    drawText(ctx, name, 76, 1716, { size: 38, weight: 600, color: C.ink });
    const studio = truncated(ctx, slide.studio, 640, 29, 500);
    drawText(ctx, studio, 76, 1764, { size: 29, weight: 500, color: C.ink, alpha: 0.6 });
    const member = truncated(ctx, `${slide.member_since} · ${slide.days_together}`, 720, 23, 500);
    drawText(ctx, member, 76, 1810, { size: 23, weight: 500, color: C.ink, alpha: 0.45 });

    drawText(ctx, slide.tagline, 1004, 1716, { size: 23, weight: 500, color: C.ink, align: 'right', alpha: 0.45 });
    ctx.restore();
}

function drawFallback(ctx, slide, t, duration, images, config) {
    ctx.fillStyle = C.night;
    ctx.fillRect(0, 0, W, H);
    drawText(ctx, String(slide.title_line1 || slide.type || ''), 76, H / 2, { size: 80, weight: 700, color: C.cream });
}

function drawSlideFrame(ctx, config, slides, index, elapsed) {
    const slide = slides[index] || slides[0];
    if (!slide) {
        return;
    }

    ctx.__yirLocale = config.locale || 'en-US';

    const drawers = {
        cover: drawCover,
        beginning: drawBeginning,
        photos: drawPhotos,
        months: drawMonths,
        selected: drawSelected,
        studio: drawStudio,
        galleries: drawGalleries,
        work: drawWork,
        finale: drawFinale,
    };

    ctx.save();
    ctx.clearRect(0, 0, W, H);
    (drawers[slide.type] || drawFallback)(ctx, slide, elapsed, Number(slide.duration) || 4200, loadedImages, config);
    drawProgress(ctx, slides, index, elapsed);
    ctx.restore();
}

function downloadBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 2000);
}

function locatePosition(slides, time) {
    let remaining = time;
    for (let i = 0; i < slides.length; i++) {
        const duration = Math.max(1, Number(slides[i].duration) || 4200);
        if (remaining < duration || i === slides.length - 1) {
            return { index: i, elapsed: Math.min(remaining, duration) };
        }
        remaining -= duration;
    }

    return { index: 0, elapsed: 0 };
}

export function mountYearInReview(root) {
    if (!root || root.dataset.yirMounted === '1') {
        return;
    }

    const configElement = root.querySelector('[data-yir-config]');
    if (!configElement) {
        return;
    }

    let config;
    try {
        config = JSON.parse(configElement.textContent);
    } catch (error) {
        return;
    }

    const slides = Array.isArray(config.slides) ? config.slides : [];
    const slideElements = Array.from(root.querySelectorAll('[data-yir-slide]'));
    const frame = root.querySelector('[data-yir-frame]');
    if (!frame || slides.length === 0 || slideElements.length !== slides.length) {
        return;
    }

    root.dataset.yirMounted = '1';

    const ui = config.ui || {};
    const locale = config.locale || 'en-US';
    const segments = Array.from(frame.querySelectorAll('[data-yir-segment]'));
    const assets = Array.isArray(config.assets) ? config.assets : [];

    assets.forEach((url) => loadImage(url));

    let index = 0;
    let elapsed = 0;
    let startedAt = 0;
    let playing = false;
    let rafId = null;
    let counterId = null;
    let exportBusy = false;
    let removed = false;

    const audio = {
        ctx: null,
        buffer: null,
        loading: null,
        source: null,
        gain: null,
        failed: false,
    };
    let soundPreference = true;
    try {
        soundPreference = window.localStorage.getItem('yir-sound') !== '0';
    } catch (error) {
        // Local storage can be unavailable in private contexts.
    }

    const durationOf = (i) => Math.max(1200, Number(slides[i]?.duration) || 4200);

    function totalDuration() {
        return slides.reduce((sum, _slide, i) => sum + durationOf(i), 0);
    }

    function timelineOffset() {
        let offset = 0;
        for (let i = 0; i < index; i++) {
            offset += durationOf(i);
        }

        return offset + elapsed;
    }

    function ensureAudioContext() {
        if (audio.ctx || audio.failed) {
            return audio.ctx;
        }

        const Ctor = window.AudioContext || window.webkitAudioContext;
        if (!Ctor) {
            audio.failed = true;
            return null;
        }

        try {
            audio.ctx = new Ctor();
        } catch (error) {
            audio.failed = true;
            return null;
        }

        return audio.ctx;
    }

    async function loadAudioBuffer() {
        if (audio.buffer || audio.failed || !config.audio) {
            return audio.buffer;
        }

        if (!audio.loading) {
            audio.loading = (async () => {
                try {
                    const ctx = ensureAudioContext();
                    if (!ctx) {
                        return null;
                    }
                    const response = await fetch(config.audio, { credentials: 'same-origin' });
                    if (!response.ok) {
                        throw new Error('Audio request failed');
                    }
                    const data = await response.arrayBuffer();
                    audio.buffer = await ctx.decodeAudioData(data);

                    return audio.buffer;
                } catch (error) {
                    audio.failed = true;
                    return null;
                }
            })();
        }

        return audio.loading;
    }

    function scheduleMusicGain(gain, ctx, startOffset, endAt) {
        const now = ctx.currentTime;
        const remaining = Math.max(0.05, endAt - startOffset);
        const fadeIn = startOffset < 0.2 ? 0.5 : 0.18;
        const fadeOut = Math.min(2.0, remaining * 0.45);

        try {
            gain.gain.cancelScheduledValues(now);
            gain.gain.setValueAtTime(0, now);
            gain.gain.linearRampToValueAtTime(MUSIC_GAIN, now + Math.min(fadeIn, remaining * 0.5));
            if (remaining > fadeOut + 0.1) {
                gain.gain.setValueAtTime(MUSIC_GAIN, now + remaining - fadeOut);
            }
            gain.gain.linearRampToValueAtTime(0, now + remaining);
        } catch (error) {
            // Gain automation is best-effort; the track still plays.
        }
    }

    async function buildExportAudioBuffer(endAt) {
        const original = audio.buffer;
        if (!original) {
            return null;
        }

        const OfflineCtor = window.OfflineAudioContext || window.webkitOfflineAudioContext;
        if (typeof OfflineCtor !== 'function') {
            return original;
        }

        const endAtSeconds = Math.min(endAt, original.duration);
        const length = Math.max(1, Math.ceil(endAtSeconds * original.sampleRate));
        const offline = new OfflineCtor(original.numberOfChannels, length, original.sampleRate);
        const source = offline.createBufferSource();
        source.buffer = original;
        const gain = offline.createGain();
        source.connect(gain).connect(offline.destination);
        scheduleMusicGain(gain, offline, 0, endAtSeconds);
        source.start(0);

        return offline.startRendering();
    }

    function isSoundAudible() {
        return Boolean(
            soundPreference &&
                !audio.failed &&
                audio.buffer &&
                audio.ctx &&
                audio.ctx.state === 'running' &&
                config.audio,
        );
    }

    function updateSoundUi() {
        const audible = isSoundAudible();
        root.dataset.sound = audible ? 'true' : 'false';
        const label = audible ? ui.mute || 'Mute' : ui.enableSound || 'Unmute';

        root.querySelectorAll('[data-yir-sound]').forEach((button) => {
            button.hidden = Boolean(audio.failed || !config.audio);
            button.setAttribute('aria-pressed', audible ? 'true' : 'false');
            button.setAttribute('aria-label', label);
            button.title = label;
        });
    }

    function persistSoundPreference() {
        try {
            window.localStorage.setItem('yir-sound', soundPreference ? '1' : '0');
        } catch (error) {
            // Local storage can be unavailable in private contexts.
        }
    }

    function stopLiveAudio(fade = 0.06) {
        const source = audio.source;
        const gain = audio.gain;
        const ctx = audio.ctx;
        audio.source = null;
        audio.gain = null;

        if (!source || !ctx) {
            return;
        }

        try {
            if (gain) {
                const now = ctx.currentTime;
                gain.gain.cancelScheduledValues(now);
                gain.gain.setValueAtTime(gain.gain.value, now);
                gain.gain.linearRampToValueAtTime(0, now + fade);
            }
            source.stop(ctx.currentTime + fade + 0.02);
        } catch (error) {
            // The source may already have ended.
        }
    }

    function startLiveAudio() {
        if (
            exportBusy ||
            !soundPreference ||
            !audio.buffer ||
            !audio.ctx ||
            audio.ctx.state !== 'running'
        ) {
            return;
        }

        const ctx = audio.ctx;
        const offset = timelineOffset() / 1000;
        const total = totalDuration() / 1000;
        const endAt = Math.min(total, audio.buffer.duration);
        if (offset >= endAt - 0.05) {
            return;
        }

        stopLiveAudio(0.04);

        try {
            const source = ctx.createBufferSource();
            source.buffer = audio.buffer;
            const gain = ctx.createGain();
            source.connect(gain).connect(ctx.destination);
            scheduleMusicGain(gain, ctx, offset, endAt);
            source.start(0, offset);
            audio.source = source;
            audio.gain = gain;
        } catch (error) {
            audio.source = null;
            audio.gain = null;
        }
    }

    async function resumeAudio(force = false) {
        if ((!force && !soundPreference) || audio.failed || !config.audio) {
            return false;
        }

        const ctx = ensureAudioContext();
        if (!ctx) {
            return false;
        }

        try {
            const bufferPromise = loadAudioBuffer();
            if (ctx.state === 'suspended') {
                await ctx.resume();
            }
            const buffer = await bufferPromise;

            return Boolean(buffer) && ctx.state === 'running';
        } catch (error) {
            return false;
        }
    }

    async function syncLiveAudio() {
        if (!soundPreference) {
            updateSoundUi();
            return;
        }

        const ready = await resumeAudio();
        updateSoundUi();

        if (ready && playing && !exportBusy) {
            startLiveAudio();
        }
    }

    function unlockAudio() {
        if (!soundPreference || audio.failed || !config.audio) {
            updateSoundUi();
            return;
        }

        const ctx = ensureAudioContext();
        if (!ctx) {
            updateSoundUi();
            return;
        }

        const attempt = ctx.state === 'suspended' ? ctx.resume() : Promise.resolve();
        Promise.resolve(attempt)
            .then(async () => {
                await loadAudioBuffer();
                updateSoundUi();
                if (playing && !exportBusy && soundPreference) {
                    startLiveAudio();
                }
            })
            .catch(() => updateSoundUi());
    }

    function toggleSound() {
        if (audio.failed || !config.audio) {
            return;
        }

        if (isSoundAudible()) {
            soundPreference = false;
            stopLiveAudio();
            persistSoundPreference();
            updateSoundUi();
            return;
        }

        soundPreference = true;
        persistSoundPreference();
        updateSoundUi();

        const ctx = ensureAudioContext();
        if (!ctx) {
            return;
        }

        const attempt = ctx.state === 'suspended' ? ctx.resume() : Promise.resolve();
        Promise.resolve(attempt)
            .then(async () => {
                await loadAudioBuffer();
                updateSoundUi();
                if (playing && !exportBusy) {
                    startLiveAudio();
                }
            })
            .catch(() => updateSoundUi());
    }

    function ensureRoot() {
        if (!document.body.contains(root)) {
            removed = true;
            stopLoop();
            stopLiveAudio(0.01);
            return false;
        }

        return true;
    }

    function stopLoop() {
        if (rafId !== null) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
    }

    function setTone(i) {
        const theme = slideElements[i]?.dataset.theme || slides[i]?.theme || 'night';
        frame.dataset.tone = theme === 'cream' || theme === 'sage' ? 'light' : 'dark';
    }

    function updateProgress() {
        segments.forEach((segment, i) => {
            const fill = segment.querySelector('.yir-progress-fill');
            if (!fill) {
                return;
            }

            let percent = 0;
            if (i < index) {
                percent = 100;
            } else if (i === index) {
                percent = clamp(elapsed / durationOf(i)) * 100;
            }

            fill.style.width = `${percent}%`;

            if (i === index) {
                segment.setAttribute('aria-current', 'true');
            } else {
                segment.removeAttribute('aria-current');
            }
        });
    }

    function formatCounter(value) {
        return new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(Math.round(value));
    }

    function runCounters(slideElement) {
        if (counterId !== null) {
            cancelAnimationFrame(counterId);
            counterId = null;
        }

        if (!slideElement) {
            return;
        }

        const counters = Array.from(slideElement.querySelectorAll('[data-countup]'));
        counters.forEach((element) => {
            if (element.dataset.final === undefined) {
                element.dataset.final = element.textContent.trim();
            }
        });

        if (counters.length === 0) {
            return;
        }

        const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        if (reduced) {
            counters.forEach((element) => {
                element.textContent = element.dataset.final;
            });
            return;
        }

        counters.forEach((element) => {
            element.textContent = formatCounter(0);
        });

        const start = performance.now() + 240;
        const duration = 1350;

        function frame(now) {
            const progress = clamp((now - start) / duration);
            const eased = easeOutExpo(progress);

            counters.forEach((element) => {
                if (progress >= 1) {
                    element.textContent = element.dataset.final;
                    return;
                }

                const target = Number(element.dataset.count || 0);
                element.textContent = formatCounter(target * eased);
            });

            if (progress < 1) {
                counterId = requestAnimationFrame(frame);
            } else {
                counterId = null;
            }
        }

        counterId = requestAnimationFrame(frame);
    }

    function activateSlide(nextIndex, restartCounters = true) {
        slideElements.forEach((element, i) => {
            const active = i === nextIndex;
            element.dataset.active = active ? 'true' : 'false';
            element.setAttribute('aria-hidden', active ? 'false' : 'true');
        });

        setTone(nextIndex);

        if (restartCounters) {
            runCounters(slideElements[nextIndex]);
        }

        updateProgress();
    }

    function setPlaying(value) {
        playing = value;
        root.dataset.playing = value ? 'true' : 'false';

        root.querySelectorAll('[data-yir-play-label]').forEach((element) => {
            element.textContent = value ? ui.pause || 'Pause' : ui.play || 'Play';
        });

        root.querySelectorAll('[data-yir-play]').forEach((element) => {
            element.setAttribute('aria-pressed', value ? 'true' : 'false');
            element.setAttribute('aria-label', value ? ui.pause || 'Pause' : ui.play || 'Play');
        });
    }

    function tick(now) {
        if (!playing || !ensureRoot()) {
            return;
        }

        elapsed = now - startedAt;
        const duration = durationOf(index);

        if (elapsed >= duration) {
            if (index < slides.length - 1) {
                index += 1;
                elapsed = 0;
                startedAt = now;
                activateSlide(index, true);
            } else {
                elapsed = duration;
                updateProgress();
                stopLoop();
                setPlaying(false);
                stopLiveAudio(0.4);
                return;
            }
        }

        updateProgress();
        rafId = requestAnimationFrame(tick);
    }

    function play() {
        if (exportBusy || !ensureRoot()) {
            return;
        }

        if (rafId !== null) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }

        if (index === slides.length - 1 && elapsed >= durationOf(index)) {
            index = 0;
            elapsed = 0;
            activateSlide(0, true);
        }

        startedAt = performance.now() - elapsed;
        setPlaying(true);
        rafId = requestAnimationFrame(tick);
        syncLiveAudio();
    }

    function pause() {
        if (playing) {
            elapsed = Math.min(durationOf(index), performance.now() - startedAt);
        }

        stopLoop();
        setPlaying(false);
        stopLiveAudio();
        updateProgress();
    }

    function togglePlay() {
        if (playing) {
            pause();
        } else {
            play();
        }
    }

    function goTo(nextIndex) {
        if (exportBusy) {
            return;
        }

        stopLoop();
        setPlaying(false);
        stopLiveAudio();

        const clamped = Math.max(0, Math.min(slides.length - 1, nextIndex));
        index = clamped;
        elapsed = 0;
        startedAt = performance.now();

        activateSlide(index, true);
    }

    function next() {
        if (index >= slides.length - 1) {
            return;
        }

        goTo(index + 1);
    }

    function previous() {
        goTo(index > 0 ? index - 1 : 0);
    }

    function setStatus(message) {
        root.querySelectorAll('[data-yir-status]').forEach((element) => {
            element.textContent = message || '';
        });
    }

    function setBusy(busy) {
        exportBusy = busy;
        root.dataset.busy = busy ? 'true' : 'false';
    }

    async function ensureAssets() {
        try {
            if (document.fonts) {
                await Promise.all([
                    document.fonts.load('600 48px Inter'),
                    document.fonts.load('700 100px Inter'),
                    document.fonts.load('800 100px Inter'),
                ]);
                await document.fonts.ready;
            }
        } catch (error) {
            // Fall back to whatever font the browser has available.
        }

        await Promise.all(assets.map((url) => loadImage(url)));
    }

    function makeCanvas() {
        const canvas = document.createElement('canvas');
        canvas.width = W;
        canvas.height = H;
        return canvas;
    }

    async function exportImage() {
        if (exportBusy) {
            return;
        }

        setBusy(true);
        pause();
        setStatus('');

        try {
            await ensureAssets();

            const canvas = makeCanvas();
            const ctx = canvas.getContext('2d');
            drawSlideFrame(ctx, config, slides, index, durationOf(index));

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
            if (!blob) {
                throw new Error('Could not render the image');
            }

            downloadBlob(blob, `${config.fileName || 'picstome'}-${String(index + 1).padStart(2, '0')}.png`);
            setStatus(ui.imageReady || '');
        } catch (error) {
            setStatus(ui.videoUnsupported || '');
        } finally {
            setBusy(false);
        }
    }

    async function exportVideo() {
        if (exportBusy) {
            return;
        }

        const supported = await detectVideoExportSupport();
        if (!supported) {
            root.querySelectorAll('[data-yir-video]').forEach((button) => {
                button.hidden = true;
            });
            return;
        }

        const overlay = root.querySelector('[data-yir-export]');
        const preview = root.querySelector('[data-yir-export-preview]');
        const progressElement = root.querySelector('[data-yir-export-progress]');
        const labelElement = root.querySelector('[data-yir-export-label]');
        const titleElement = root.querySelector('[data-yir-export-title]');
        const cancelButton = root.querySelector('[data-yir-export-cancel]');

        setBusy(true);
        pause();
        setStatus('');
        const exportAudioPromise = resumeAudio(true);

        try {
            await ensureAssets();
        } catch (error) {
            setBusy(false);
            return;
        }

        const canvas = makeCanvas();
        canvas.className = 'yir-export-canvas';
        const ctx = canvas.getContext('2d');
        preview?.replaceChildren(canvas);

        if (titleElement) {
            titleElement.textContent = ui.preparingVideo || '';
        }
        if (labelElement) {
            labelElement.textContent = '';
        }
        if (progressElement) {
            progressElement.style.width = '0%';
        }

        overlay?.classList.add('is-open');
        overlay?.setAttribute('aria-hidden', 'false');

        const total = slides.reduce((sum, _slide, i) => sum + durationOf(i), 0);
        const totalSeconds = total / 1000;
        let cancelled = false;
        let output = null;

        const cancel = () => {
            cancelled = true;
        };

        cancelButton?.addEventListener('click', cancel, { once: true });

        try {
            const audioReady = await exportAudioPromise;
            let exportAudioBuffer = null;
            if (audioReady && audio.buffer) {
                try {
                    exportAudioBuffer = await buildExportAudioBuffer(totalSeconds);
                } catch (error) {
                    exportAudioBuffer = null;
                }
            }

            if (cancelled) {
                setStatus(ui.exportCancelled || '');
                return;
            }

            const sampleRate = exportAudioBuffer?.sampleRate ?? audio.buffer?.sampleRate ?? 48000;
            const numberOfChannels = Math.min(2, Math.max(1, exportAudioBuffer?.numberOfChannels ?? 2));
            const { Output, BufferTarget, Mp4OutputFormat, CanvasSource, AudioBufferSource, Quality } =
                await loadVideoExportModules(sampleRate, numberOfChannels);

            const target = new BufferTarget();
            output = new Output({
                format: new Mp4OutputFormat({ fastStart: 'in-memory' }),
                target,
            });

            const videoSource = new CanvasSource(canvas, {
                codec: 'avc',
                quality: new Quality({ bitrate: EXPORT_VIDEO_BITRATE }),
                keyFrameInterval: 2,
            });
            output.addVideoTrack(videoSource, { frameRate: EXPORT_FRAME_RATE });

            let audioSource = null;
            if (exportAudioBuffer) {
                audioSource = new AudioBufferSource({
                    codec: 'aac',
                    quality: new Quality({ bitrate: EXPORT_AUDIO_BITRATE }),
                });
                output.addAudioTrack(audioSource);
            }

            await output.start();
            drawSlideFrame(ctx, config, slides, 0, 0);

            if (audioSource && exportAudioBuffer) {
                await audioSource.add(exportAudioBuffer);
            }

            const frameDuration = 1 / EXPORT_FRAME_RATE;
            const frameCount = Math.max(1, Math.ceil(totalSeconds * EXPORT_FRAME_RATE));

            for (let frame = 0; frame < frameCount; frame++) {
                if (cancelled) {
                    break;
                }

                const elapsedMs = Math.min(frame * frameDuration * 1000, total);
                const position = locatePosition(slides, elapsedMs);
                drawSlideFrame(ctx, config, slides, position.index, position.elapsed);
                await videoSource.add(frame * frameDuration, frameDuration);

                const secondsLeft = Math.max(1, Math.ceil((total - elapsedMs) / 1000));
                if (titleElement) {
                    titleElement.textContent = String(ui.recordingVideo || '').replace(':seconds', String(secondsLeft));
                }
                if (progressElement) {
                    progressElement.style.width = `${clamp(elapsedMs / total) * 100}%`;
                }
                if (labelElement) {
                    labelElement.textContent = `${Math.round(elapsedMs / 1000)} / ${Math.round(totalSeconds)} s`;
                }
            }

            if (cancelled) {
                await output.cancel();
                setStatus(ui.exportCancelled || '');
                return;
            }

            await output.finalize();

            if (!target.buffer) {
                throw new Error('No video data was produced');
            }

            const blob = new Blob([target.buffer], { type: 'video/mp4' });
            if (titleElement) {
                titleElement.textContent = ui.recordingDone || '';
            }
            downloadBlob(blob, `${config.fileName || 'picstome'}.mp4`);
            setStatus(ui.recordingDone || '');
        } catch (error) {
            if (output && output.state !== 'finalized' && output.state !== 'canceled') {
                try {
                    await output.cancel();
                } catch (cancelError) {
                    // The output may already be closed.
                }
            }
            setStatus(cancelled ? ui.exportCancelled || '' : ui.videoUnsupported || '');
        } finally {
            cancelButton?.removeEventListener('click', cancel);
            overlay?.classList.remove('is-open');
            overlay?.setAttribute('aria-hidden', 'true');
            preview?.replaceChildren();
            setBusy(false);
        }
    }

    root.querySelectorAll('[data-yir-play]').forEach((button) => {
        button.addEventListener('click', togglePlay);
    });
    root.querySelectorAll('[data-yir-prev]').forEach((button) => {
        button.addEventListener('click', previous);
    });
    root.querySelectorAll('[data-yir-next]').forEach((button) => {
        button.addEventListener('click', next);
    });
    segments.forEach((segment, i) => {
        segment.addEventListener('click', (event) => {
            event.stopPropagation();
            goTo(i);
        });
    });
    root.querySelectorAll('[data-yir-image]').forEach((button) => {
        button.addEventListener('click', exportImage);
    });
    root.querySelectorAll('[data-yir-video]').forEach((button) => {
        button.addEventListener('click', exportVideo);
    });
    root.querySelectorAll('[data-yir-sound]').forEach((button) => {
        button.addEventListener('click', toggleSound);
    });

    const videoButtons = Array.from(root.querySelectorAll('[data-yir-video]'));
    if (videoButtons.length > 0) {
        detectVideoExportSupport().then((supported) => {
            if (!document.body.contains(root)) {
                return;
            }

            videoButtons.forEach((button) => {
                button.hidden = !supported;
            });
            root.dataset.videoExport = supported ? 'true' : 'false';
        });
    }

    root.addEventListener(
        'pointerdown',
        (event) => {
            if (event.target instanceof Element && event.target.closest('button, a, select, input, textarea')) {
                return;
            }
            unlockAudio();
        },
        { capture: true, passive: true },
    );

    const yearSelect = root.querySelector('[data-yir-year-select]');
    yearSelect?.addEventListener('change', () => {
        if (yearSelect.value) {
            window.location.href = yearSelect.value;
        }
    });

    function onKeydown(event) {
        if (!document.body.contains(root)) {
            window.removeEventListener('keydown', onKeydown);
            return;
        }

        if (exportBusy) {
            return;
        }

        const target = event.target;
        if (target instanceof HTMLElement && ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)) {
            return;
        }

        unlockAudio();

        if (event.key === 'ArrowRight') {
            event.preventDefault();
            next();
        } else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            previous();
        } else if (event.key === ' ' || event.key === 'Spacebar') {
            if (target instanceof HTMLElement && target.closest('button, a')) {
                return;
            }
            event.preventDefault();
            togglePlay();
        }
    }

    window.addEventListener('keydown', onKeydown);

    document.addEventListener(
        'visibilitychange',
        () => {
            if (document.hidden && playing) {
                pause();
            }
        },
        { passive: true },
    );

    root.dataset.ready = 'true';
    activateSlide(0, true);
    setPlaying(false);

    if (config.audio) {
        ensureAudioContext();
        loadAudioBuffer().then(() => {
            updateSoundUi();
            if (playing && soundPreference && !audio.source) {
                syncLiveAudio();
            }
        });
    }
    updateSoundUi();

    const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (!reducedMotion) {
        play();
    }
}

function boot() {
    document.querySelectorAll('[data-year-in-review]').forEach((root) => mountYearInReview(root));
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}

document.addEventListener('livewire:navigated', boot);
