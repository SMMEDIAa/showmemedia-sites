// ShowMeMedia 3D coin (three.js). Source file; the page loads the bundled assets/js/coin3d.js.
// Build: npx esbuild assets/js/coin3d.src.js --bundle --minify --format=esm --outfile=assets/js/coin3d.js
import {
  WebGLRenderer, Scene, PerspectiveCamera, Group, Mesh, CircleGeometry, LatheGeometry, Vector2,
  MeshPhysicalMaterial, CanvasTexture, SRGBColorSpace, PMREMGenerator, DirectionalLight, PointLight,
  RepeatWrapping, NeutralToneMapping, NoColorSpace
} from 'three';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';

const CREAM = '#f3eee9', INK = '#1f1b2e', BRICK = '#ad2e25', PAPER = '#fffdfb';

function faceCanvases(size) {
  const c = document.createElement('canvas'); c.width = c.height = size;
  const h = document.createElement('canvas'); h.width = h.height = size;
  const g = c.getContext('2d'), b = h.getContext('2d');
  const s = size / 200, cx = size / 2;
  const disc = (ctx, r, fill) => { ctx.beginPath(); ctx.arc(cx, cx, r * s, 0, Math.PI * 2); ctx.fillStyle = fill; ctx.fill(); };
  const ring = (ctx, r, w, stroke) => { ctx.beginPath(); ctx.arc(cx, cx, r * s, 0, Math.PI * 2); ctx.lineWidth = w * s; ctx.strokeStyle = stroke; ctx.stroke(); };
  // colour: same layout as the site's badge (r98 cream, r84 ink ring, r70 brick, "SM")
  disc(g, 100, CREAM); ring(g, 84, 5, INK); disc(g, 70, BRICK);
  g.fillStyle = PAPER; g.textAlign = 'center'; g.font = `${56 * s}px "Alfa Slab One", Georgia, serif`;
  g.fillText('SM', cx, 121 * s);
  // height map: raised rim and ring, recessed red field, raised letters
  disc(b, 100, '#8a8a8a'); disc(b, 92, '#9a9a9a'); ring(b, 84, 6, '#d8d8d8'); disc(b, 72, '#6a6a6a');
  b.filter = `blur(${0.8 * s}px)`; b.fillStyle = '#ffffff'; b.textAlign = 'center';
  b.font = `${56 * s}px "Alfa Slab One", Georgia, serif`; b.fillText('SM', cx, 121 * s); b.filter = 'none';
  return [c, h];
}

function reedCanvas() {
  const c = document.createElement('canvas'); c.width = 512; c.height = 8;
  const g = c.getContext('2d');
  for (let x = 0; x < 512; x += 4) { g.fillStyle = '#dcdcdc'; g.fillRect(x, 0, 2, 8); g.fillStyle = '#5a5a5a'; g.fillRect(x + 2, 0, 2, 8); }
  return c;
}

export async function mountCoin(host) {
  const canvas = host.querySelector('canvas');
  let renderer;
  try { renderer = new WebGLRenderer({ canvas, antialias: true, alpha: true, powerPreference: 'low-power' }); }
  catch (e) { return false; }
  try { await document.fonts.load('56px "Alfa Slab One"'); } catch (e) {}
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
  renderer.setPixelRatio(Math.min(devicePixelRatio || 1, 2));
  renderer.toneMapping = NeutralToneMapping; renderer.toneMappingExposure = 0.95;

  const scene = new Scene();
  const pmrem = new PMREMGenerator(renderer);
  scene.environment = pmrem.fromScene(new RoomEnvironment(), 0.04).texture; scene.environmentIntensity = 0.55;
  const cam = new PerspectiveCamera(30, 1, 0.1, 50); cam.position.set(0, 0, 6.2);

  const key = new DirectionalLight(0xfff1e6, 2.2); key.position.set(-3, 4, 5); scene.add(key);
  const red = new PointLight(0xff3b2a, 26, 14, 1.6); red.position.set(3.2, -1.2, -1.5); scene.add(red);
  const fill = new PointLight(0xffd7c4, 6, 12, 2); fill.position.set(2, 2.5, 3); scene.add(fill);

  const R = 1, T = 0.14, B = 0.06; // radius, half thickness, bevel
  const [col, hgt] = faceCanvases(1024);
  const map = new CanvasTexture(col); map.colorSpace = SRGBColorSpace; map.anisotropy = 8;
  const bump = new CanvasTexture(hgt); bump.colorSpace = NoColorSpace;
  const faceMat = new MeshPhysicalMaterial({ map, bumpMap: bump, bumpScale: 14, roughness: 0.4, metalness: 0.02, clearcoat: 1, clearcoatRoughness: 0.06 });
  const reed = new CanvasTexture(reedCanvas()); reed.wrapS = reed.wrapT = RepeatWrapping; reed.repeat.set(14, 1); reed.colorSpace = NoColorSpace;
  const rimMat = new MeshPhysicalMaterial({ color: 0xece3da, metalness: 0.7, roughness: 0.3, bumpMap: reed, bumpScale: 6, clearcoat: 0.6, clearcoatRoughness: 0.2 });

  const coin = new Group();
  const front = new Mesh(new CircleGeometry(R - B * 0.6, 128), faceMat); front.position.z = T; coin.add(front);
  const back = new Mesh(new CircleGeometry(R - B * 0.6, 128), faceMat); back.position.z = -T; back.rotation.y = Math.PI; coin.add(back);
  // rim: bevel + edge, lathed around Y then turned so the faces look at the camera
  const prof = [];
  const steps = 8;
  for (let i = 0; i <= steps; i++) { const a = (i / steps) * Math.PI / 2; prof.push(new Vector2(R - B + Math.sin(a) * B, T - B + Math.cos(a) * B)); }
  for (let i = 0; i <= steps; i++) { const a = Math.PI / 2 + (i / steps) * Math.PI / 2; prof.push(new Vector2(R - B + Math.sin(a) * B, -T + B + Math.cos(a) * B)); }
  prof.unshift(new Vector2(R - B * 0.6 - 0.001, T)); prof.push(new Vector2(R - B * 0.6 - 0.001, -T));
  const rimGeo = new LatheGeometry(prof.reverse(), 160);
  const rim = new Mesh(rimGeo, rimMat); rim.rotation.x = Math.PI / 2; coin.add(rim);
  const pivot = new Group(); pivot.add(coin); scene.add(pivot);

  // sizing
  const size = () => { const r = host.getBoundingClientRect(); const w = Math.max(1, r.width), h = Math.max(1, r.height); renderer.setSize(w, h, false); cam.aspect = w / h; cam.updateProjectionMatrix(); };
  size(); new ResizeObserver(size).observe(host);

  // motion state
  let spin = -0.5, vel = reduce ? 0 : 0.35, tx = 0, ty = 0, px = 0, py = 0, drag = null, visible = true, t0 = performance.now();
  const idle = reduce ? 0 : 0.35;
  addEventListener('pointermove', e => { if (reduce) return; tx = (e.clientX / innerWidth - 0.5) * 0.7; ty = (e.clientY / innerHeight - 0.5) * 0.5; }, { passive: true });
  canvas.addEventListener('pointerdown', e => { drag = { x: e.clientX, t: performance.now() }; canvas.setPointerCapture(e.pointerId); host.classList.add('grab'); });
  canvas.addEventListener('pointermove', e => { if (!drag) return; const now = performance.now(), dx = e.clientX - drag.x; spin += dx * 0.012; vel = (dx * 0.012) / Math.max(0.016, (now - drag.t) / 1000); drag = { x: e.clientX, t: now }; if (reduce) draw(); });
  const end = () => { drag = null; host.classList.remove('grab'); };
  canvas.addEventListener('pointerup', end); canvas.addEventListener('pointercancel', end);
  new IntersectionObserver(es => { visible = es[0].isIntersecting; if (visible) loop(); }).observe(host);

  function draw() {
    const t = (performance.now() - t0) / 1000;
    px += (tx - px) * 0.06; py += (ty - py) * 0.06;
    pivot.rotation.set(0.18 + py, px, reduce ? 0 : Math.sin(t * 0.9) * 0.04);
    coin.rotation.y = spin;
    pivot.position.y = reduce ? 0 : Math.sin(t * 1.1) * 0.06;
    renderer.render(scene, cam);
  }
  let last = performance.now(), raf = 0;
  function loop() {
    cancelAnimationFrame(raf);
    const tick = now => {
      const dt = Math.min(0.05, (now - last) / 1000); last = now;
      if (!drag) { vel += (idle - vel) * Math.min(1, dt * 1.6); spin += vel * dt; }
      draw();
      if (visible && !document.hidden && !reduce) raf = requestAnimationFrame(tick);
    };
    last = performance.now(); raf = requestAnimationFrame(tick);
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden && visible) loop(); });
  draw(); loop();
  host.classList.add('live');
  return true;
}
