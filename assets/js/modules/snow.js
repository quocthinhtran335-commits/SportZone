// Hiệu ứng tuyết rơi toàn trang cho SportZone (canvas 2D nhiều lớp, tối ưu hiệu năng).

let canvas = null;
let ctx = null;
let rafId = 0;
let width = 0;
let height = 0;
let dpr = 1;
let flakes = [];
let lastTime = 0;
let initialized = false;

const reducedMotionQuery = typeof window !== 'undefined' && window.matchMedia
  ? window.matchMedia('(prefers-reduced-motion: reduce)')
  : null;

function rand(min, max) {
  return min + Math.random() * (max - min);
}

function createFlake(randomY = false) {
  const depth = Math.random(); // 0 = xa, 1 = gần
  const isCrystal = depth > 0.55 && Math.random() > 0.3;
  const radius = isCrystal
    ? rand(5, 9)
    : rand(2 + depth * 1.6, 4 + depth * 3.4);

  return {
    x: rand(0, width || window.innerWidth),
    y: randomY ? rand(-20, height || window.innerHeight) : rand(-40, -8),
    radius,
    depth,
    isCrystal,
    vy: rand(26, 48) + depth * 44,
    vx: rand(-10, 14),
    swayAmp: rand(12, 30) * (0.5 + depth * 0.7),
    swayFreq: rand(0.6, 1.45),
    phase: rand(0, Math.PI * 2),
    angle: rand(0, Math.PI * 2),
    spin: rand(-0.85, 0.85),
    alpha: rand(0.65, 0.95),
    tint: Math.random() > 0.2 ? 'ice' : 'mint',
  };
}

function targetFlakeCount() {
  const w = width || window.innerWidth;
  if (w < 640) return 52;
  if (w < 1024) return 82;
  return 115;
}

function resize() {
  if (!canvas) return;
  dpr = Math.min(window.devicePixelRatio || 1, 2);
  width = window.innerWidth;
  height = window.innerHeight;
  canvas.width = Math.floor(width * dpr);
  canvas.height = Math.floor(height * dpr);
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

  const target = targetFlakeCount();
  while (flakes.length < target) flakes.push(createFlake(true));
  if (flakes.length > target) flakes.length = target;
}

function drawCrystal(f) {
  const r = f.radius;
  ctx.save();
  ctx.translate(f.x, f.y);
  ctx.rotate(f.angle);

  // Viền mờ nhẹ giúp bông tuyết nổi bật trên cả nền trắng lẫn nền xanh đậm
  ctx.shadowColor = f.tint === 'mint'
    ? 'rgba(68, 102, 16, 0.34)'
    : 'rgba(42, 108, 176, 0.38)';
  ctx.shadowBlur = 6;

  ctx.strokeStyle = f.tint === 'mint'
    ? `rgba(198, 236, 128, ${f.alpha})`
    : `rgba(176, 222, 255, ${f.alpha})`;
  ctx.lineWidth = Math.max(1.2, r * 0.16);
  ctx.lineCap = 'round';

  for (let i = 0; i < 6; i++) {
    ctx.rotate(Math.PI / 3);
    ctx.beginPath();
    ctx.moveTo(0, 0);
    ctx.lineTo(0, -r);
    const branchY = -r * 0.58;
    const branchLen = r * 0.3;
    ctx.moveTo(0, branchY);
    ctx.lineTo(-branchLen, branchY - branchLen * 0.75);
    ctx.moveTo(0, branchY);
    ctx.lineTo(branchLen, branchY - branchLen * 0.75);
    ctx.stroke();
  }

  ctx.fillStyle = `rgba(255, 255, 255, ${Math.min(1, f.alpha + 0.08)})`;
  ctx.beginPath();
  ctx.arc(0, 0, r * 0.2, 0, Math.PI * 2);
  ctx.fill();

  ctx.restore();
}

function drawOrb(f) {
  const r = f.radius;
  const grad = ctx.createRadialGradient(f.x, f.y, 0, f.x, f.y, r);
  if (f.tint === 'mint') {
    grad.addColorStop(0, `rgba(255, 255, 255, ${f.alpha})`);
    grad.addColorStop(0.5, `rgba(206, 240, 146, ${f.alpha * 0.9})`);
    grad.addColorStop(1, 'rgba(176, 224, 104, 0)');
  } else {
    grad.addColorStop(0, `rgba(255, 255, 255, ${f.alpha})`);
    grad.addColorStop(0.45, `rgba(174, 218, 255, ${f.alpha * 0.92})`);
    grad.addColorStop(1, 'rgba(120, 188, 246, 0)');
  }

  ctx.save();
  ctx.shadowColor = 'rgba(46, 112, 178, 0.26)';
  ctx.shadowBlur = 5;
  ctx.fillStyle = grad;
  ctx.beginPath();
  ctx.arc(f.x, f.y, r, 0, Math.PI * 2);
  ctx.fill();
  ctx.restore();
}

function step(now) {
  if (!canvas || !canvas.isConnected || document.hidden || reducedMotionQuery?.matches) {
    rafId = 0;
    return;
  }

  const dt = Math.min((now - (lastTime || now)) / 1000, 0.05);
  lastTime = now;
  const t = now / 1000;

  ctx.clearRect(0, 0, width, height);

  for (let i = 0; i < flakes.length; i++) {
    const f = flakes[i];
    const sway = Math.sin(t * f.swayFreq + f.phase) * f.swayAmp;
    f.y += f.vy * dt;
    f.x += (f.vx + sway * 0.55) * dt;
    f.angle += f.spin * dt;

    if (f.y - f.radius > height + 16) {
      flakes[i] = createFlake(false);
      continue;
    }
    if (f.x < -24) f.x = width + 20;
    else if (f.x > width + 24) f.x = -20;

    if (f.isCrystal) drawCrystal(f);
    else drawOrb(f);
  }

  rafId = requestAnimationFrame(step);
}

function startLoop() {
  if (rafId || document.hidden || reducedMotionQuery?.matches) return;
  lastTime = performance.now();
  rafId = requestAnimationFrame(step);
}

function stopLoop() {
  if (rafId) {
    cancelAnimationFrame(rafId);
    rafId = 0;
  }
  if (ctx) ctx.clearRect(0, 0, width, height);
}

export function initSnow() {
  if (typeof document === 'undefined' || !document.body) return;

  if (!canvas) {
    canvas = document.createElement('canvas');
    canvas.className = 'sz-snow';
    canvas.setAttribute('aria-hidden', 'true');
    ctx = canvas.getContext('2d');
  }

  if (!canvas.isConnected) {
    document.body.appendChild(canvas);
  }

  if (!initialized) {
    initialized = true;
    resize();
    window.addEventListener('resize', resize, { passive: true });
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) stopLoop();
      else startLoop();
    });
    reducedMotionQuery?.addEventListener?.('change', e => {
      if (e.matches) stopLoop();
      else startLoop();
    });
  }

  startLoop();
}
