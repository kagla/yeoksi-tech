// 장면을 만드는 데 쓰는 공통 도구: 화면 준비, 모양 만들기, 사람, 카메라와 손동작.
import {
  WebGLRenderer, Scene, PerspectiveCamera, Group, Mesh, InstancedMesh, Object3D, Vector3, Color, CanvasTexture, SRGBColorSpace, ACESFilmicToneMapping, PCFShadowMap,
  MeshStandardMaterial, SpriteMaterial, Sprite, AdditiveBlending, NormalBlending, DoubleSide, BufferGeometry, Float32BufferAttribute,
  BoxGeometry, CylinderGeometry, SphereGeometry, ConeGeometry, CapsuleGeometry, LatheGeometry, TubeGeometry, CatmullRomCurve3, PlaneGeometry, Vector2,
} from 'three';
import { mergeGeometries } from 'three/addons/utils/BufferGeometryUtils.js';
import { RoundedBoxGeometry } from 'three/addons/geometries/RoundedBoxGeometry.js';

export function studio(canvas, { still = false, onLost, view, limits = [-0.4, 0.4, -0.08, 0.25], tick, exposure = 1.1, zoomIn = 3 }) {
  const renderer = new WebGLRenderer({ canvas, antialias: true, powerPreference: 'low-power' });
  renderer.toneMapping = ACESFilmicToneMapping; renderer.toneMappingExposure = exposure;
  renderer.shadowMap.enabled = true; renderer.shadowMap.type = PCFShadowMap;
  const scene = new Scene(), camera = new PerspectiveCamera(30, 1, 0.3, 160);
  let seed = 11; const rnd = () => (seed = (seed * 16807) % 2147483647) / 2147483647;

  /* 모양 */
  const mats = new Map();
  const mat = (color, roughness = 0.85, extra) => {
    if (typeof color !== 'number') return color;
    const key = color + '/' + roughness + JSON.stringify(extra || 0);
    if (!mats.has(key)) mats.set(key, new MeshStandardMaterial({ color, roughness, ...extra }));
    return mats.get(key);
  };
  const add = (geometry, material, x = 0, y = 0, z = 0, parent = scene, cast = true) => {
    const m = new Mesh(geometry, mat(material)); m.position.set(x, y, z); m.castShadow = cast; m.receiveShadow = true; parent.add(m); return m;
  };
  const box = (w, h, d, c, x, y, z, p, cast) => add(new BoxGeometry(w, h, d), c, x, y, z, p, cast);
  const soft = (w, h, d, c, x, y, z, p, r = 0.03) => add(new RoundedBoxGeometry(w, h, d, 2, Math.min(r, w / 2.1, h / 2.1, d / 2.1)), c, x, y, z, p);
  const cyl = (a, b, h, c, x, y, z, p, n = 18, cast) => add(new CylinderGeometry(a, b, h, n), c, x, y, z, p, cast);
  const ball = (r, c, x, y, z, p, n = 14) => add(new SphereGeometry(r, n, Math.max(6, n - 4)), c, x, y, z, p);
  const cone = (r, h, c, x, y, z, p, n = 18) => add(new ConeGeometry(r, h, n), c, x, y, z, p);
  const lathe = (points, c, x, y, z, p, n = 28) => add(new LatheGeometry(points.map(([a, b]) => new Vector2(a, b)), n), c, x, y, z, p);
  const tube = (points, r, c, p, n = 20, side = 6) => add(new TubeGeometry(new CatmullRomCurve3(points.map((v) => new Vector3(...v))), n, r, side), c, 0, 0, 0, p);
  const paint = (w, h, draw) => { const c = document.createElement('canvas'); c.width = w; c.height = h; draw(c.getContext('2d'), w, h); const t = new CanvasTexture(c); t.colorSpace = SRGBColorSpace; t.anisotropy = 4; return t; };
  const glow = paint(64, 64, (g) => { const r = g.createRadialGradient(32, 32, 0, 32, 32, 32); r.addColorStop(0, 'rgba(255,255,255,1)'); r.addColorStop(0.35, 'rgba(255,255,255,.4)'); r.addColorStop(1, 'rgba(255,255,255,0)'); g.fillStyle = r; g.fillRect(0, 0, 64, 64); });
  const halo = (x, y, z, size, color, p = scene, plain = false) => { const s = new Sprite(new SpriteMaterial({ map: glow, color, blending: plain ? NormalBlending : AdditiveBlending, depthWrite: false, transparent: true, opacity: 0, fog: false })); s.position.set(x, y, z); s.scale.setScalar(size); p.add(s); return s; };
  // 가운데가 접힌 잎. 끝은 z 쪽을 향한다.
  const leaf = (w, l, bend = 0.25) => {
    const g = new BufferGeometry(), v = [0, 0, 0, w / 2, 0.06 * l, l * 0.4, 0, -0.02 * l, l * 0.45, -w / 2, 0.06 * l, l * 0.4, 0, -bend * l, l];
    g.setAttribute('position', new Float32BufferAttribute(v, 3)); g.setAttribute('uv', new Float32BufferAttribute(v.filter((_, i) => i % 3 < 2), 2)); g.setIndex([0, 2, 1, 0, 3, 2, 2, 4, 1, 3, 4, 2]); g.computeVertexNormals(); return g;
  };
  const o = new Object3D(), tint = new Color();
  // 같은 모양을 많이 놓는다. each(물체, 색, 번호)에서 자리와 색을 정한다.
  const many = (geometry, material, n, each, parent = scene, cast = true) => {
    const m = new InstancedMesh(geometry, mat(material), n); m.castShadow = cast; m.receiveShadow = true;
    for (let i = 0; i < n; i++) { o.position.set(0, 0, 0); o.rotation.set(0, 0, 0); o.scale.set(1, 1, 1); tint.set(0xffffff); each(o, tint, i); o.updateMatrix(); m.setMatrixAt(i, o.matrix); m.setColorAt(i, tint); }
    parent.add(m); return m;
  };
  // 잎 덩어리: 공 모양 자리마다 잎을 바깥으로 세운다.
  const leafMat = new MeshStandardMaterial({ color: 0xffffff, roughness: 0.7, side: DoubleSide });
  const foliage = (geometry, blobs, n, colors, parent, cast = true) => many(geometry, leafMat, n, (q, c, i) => {
    const [x, y, z, r, f = 1] = blobs[i % blobs.length], a = rnd() * 6.283, b = Math.acos(1 - 1.75 * rnd()), k = r * (0.62 + rnd() * 0.42);
    q.position.set(x + Math.sin(b) * Math.cos(a) * k, y + Math.cos(b) * k * f, z + Math.sin(b) * Math.sin(a) * k); q.rotation.order = 'YXZ'; q.rotation.set((rnd() - 0.35) * 1.3, Math.PI / 2 - a + (rnd() - 0.5) * 1.4, (rnd() - 0.5) * 0.8); q.scale.setScalar(0.7 + rnd() * 0.6);
    c.set(colors[i % colors.length]).offsetHSL((rnd() - 0.5) * 0.025, 0, (rnd() - 0.5) * 0.09 + Math.cos(b) * 0.05);
  }, parent, cast);

  /* 사람. 키 1.65. 어깨, 팔꿈치, 머리를 움직일 수 있게 돌려준다. */
  const person = ({ skin = 0xe9b998, hair = 0x2d211d, top = 0xf4efe6, bottom = 0x39424c, shoes = 0x2a2422, apron, skirt, long, bag }, x, y, z, turn = 0, p = scene) => {
    const g = new Group(); g.position.set(x, y, z); g.rotation.y = turn; p.add(g);
    const leg = (s) => { const h = new Group(); h.position.set(s * 0.085, 0.84, 0); g.add(h); add(new CapsuleGeometry(0.072, 0.62, 4, 10), skirt ? skin : bottom, 0, -0.4, 0, h); soft(0.1, 0.07, 0.24, shoes, 0, -0.805, 0.04, h, 0.03); return h; };
    const legs = [leg(-1), leg(1)];
    lathe([[0.135, 0.78], [0.165, 0.86], [0.15, 0.98], [0.14, 1.06], [0.175, 1.24], [0.17, 1.34], [0.11, 1.41], [0.05, 1.44], [0.05, 1.5]], top, 0, 0, 0, g, 18).scale.z = 0.72;
    if (skirt) lathe([[0.15, 1.05], [0.17, 0.95], [0.29, 0.42]], mat(skirt, 0.85, { side: DoubleSide }), 0, 0, 0, g, 20).scale.z = 0.85; else lathe([[0, 0.72], [0.15, 0.74], [0.17, 0.9], [0.15, 1]], bottom, 0, 0, 0, g, 18).scale.z = 0.74;
    if (apron) { lathe([[0.158, 1.04], [0.182, 0.9], [0.215, 0.5]], mat(apron, 0.85, { side: DoubleSide }), 0, 0, 0.005, g, 18).scale.z = 0.86; soft(0.2, 0.3, 0.02, apron, 0, 1.18, 0.128, g, 0.008); }
    if (bag) soft(0.1, 0.24, 0.3, bag, -0.27, 0.8, 0, g, 0.04);
    const arm = (s) => { const u = new Group(); u.position.set(s * 0.185, 1.33, 0); u.rotation.z = s * 0.12; g.add(u); add(new CapsuleGeometry(0.052, 0.2, 4, 10), top, 0, -0.13, 0, u); const f = new Group(); f.position.y = -0.28; u.add(f); add(new CapsuleGeometry(0.043, 0.17, 4, 10), top, 0, -0.1, 0, f); ball(0.048, skin, 0, -0.25, 0, f, 10); return [u, f]; };
    const left = arm(-1), right = arm(1), head = new Group(); head.position.y = 1.5; g.add(head);
    cyl(0.045, 0.05, 0.1, skin, 0, -0.01, 0, head, 10); ball(0.118, skin, 0, 0.115, 0.008, head, 18).scale.set(0.9, 1.08, 0.96); ball(0.016, skin, 0, 0.095, 0.122, head, 8);
    for (const s of [-1, 1]) ball(0.0125, 0x201a18, s * 0.04, 0.118, 0.112, head, 8);
    const cap = add(new SphereGeometry(0.128, 20, 14, 0, 6.283, 0, 1.75), hair, 0, 0.13, -0.014, head); cap.rotation.x = -0.42; cap.scale.set(0.94, 1.04, 1);
    if (long) add(new CapsuleGeometry(0.095, 0.17, 4, 12), hair, 0, -0.02, -0.06, head).scale.z = 0.62; else if (hair !== 0x2d211d) ball(0.055, hair, 0, 0.23, -0.085, head, 12);
    return { g, legs, left, right, head };
  };
  // 걷는 모습
  const walk = (p, t, k = 1) => { const s = Math.sin(t) * 0.42 * k; p.legs[0].rotation.x = s; p.legs[1].rotation.x = -s; p.left[0].rotation.x = -s * 0.8; p.right[0].rotation.x = s * 0.8; p.left[1].rotation.x = p.right[1].rotation.x = -0.25; p.g.position.y = (p.y0 ??= p.g.position.y) + Math.abs(Math.cos(t)) * 0.018; };

  /* 움직이지 않는 부품을 재질별로 합친다. skip 은 따로 움직이는 묶음이고, 그 안의 것도 묶음마다 합친다. */
  const merge = (skip = []) => {
    scene.updateMatrixWorld(true); const roots = new Set(skip);
    for (const root of [scene, ...skip]) {
      const groups = new Map(), inv = root.matrixWorld.clone().invert();
      const collect = (n) => { if (n !== root && roots.has(n)) return; if (n.isMesh && !n.isInstancedMesh && !n.material.transparent && !n.userData.own) { const k = n.material.uuid + n.castShadow; if (!groups.has(k)) groups.set(k, []); groups.get(k).push(n); } n.children.forEach(collect); };
      collect(root);
      for (const list of groups.values()) {
        if (list.length < 2) continue;
        const parts = list.map((m) => { const g = m.geometry.index ? m.geometry.toNonIndexed() : m.geometry.clone(); for (const k of Object.keys(g.attributes)) if (!['position', 'normal', 'uv'].includes(k)) g.deleteAttribute(k); g.clearGroups(); return g.applyMatrix4(inv.clone().multiply(m.matrixWorld)); });
        const whole = new Mesh(mergeGeometries(parts), list[0].material); whole.castShadow = list[0].castShadow; whole.receiveShadow = true;
        list.forEach((m) => { m.removeFromParent(); m.geometry.dispose(); }); parts.forEach((g) => g.dispose()); root.add(whole);
      }
    }
    renderer.shadowMap.autoUpdate = false; renderer.shadowMap.needsUpdate = true;
  };

  /* 카메라와 손동작 */
  let v = view(16, 9), yaw = 0, pitch = 0, wantYaw = 0, wantPitch = 0, hoverX = 0, hoverY = 0, intro = still ? 1 : 0, time = still ? 30 : 0, last = 0, frame = 0, visible = true, dead = false, ready = false, drag = null, shade = 0;
  const target = new Vector3();
  const place = () => {
    const e = 1 - Math.pow(1 - intro, 3), a = v.yaw + yaw - (1 - e) * 0.22, p = v.pitch + pitch, r = v.dist + (1 - e) * zoomIn; target.set(...v.target);
    camera.position.set(target.x + Math.sin(a) * Math.cos(p) * r, target.y + Math.sin(p) * r, target.z + Math.cos(a) * Math.cos(p) * r); camera.lookAt(target);
  };
  const step = (dt) => { time += dt; intro = Math.min(1, intro + dt / 2.4); const k = 1 - Math.exp(-dt * 6); yaw += (wantYaw + hoverX * 0.05 - yaw) * k; pitch += (wantPitch + hoverY * 0.02 - pitch) * k; if (tick) tick(dt, time); if (shade > 0) { shade -= dt; renderer.shadowMap.needsUpdate = true; } };
  const draw = () => { place(); renderer.render(scene, camera); };
  const resize = () => {
    const w = canvas.clientWidth, h = canvas.clientHeight; if (!w || !h) return; v = view(w, h);
    renderer.setPixelRatio(Math.min(devicePixelRatio || 1, w > 900 ? 1.6 : 2)); renderer.setSize(w, h, false); camera.aspect = w / h; camera.fov = v.fov;
    camera.setViewOffset(w, h, (v.shift?.[0] || 0) * w, (v.shift?.[1] || 0) * h, w, h); camera.updateProjectionMatrix(); if (ready) draw();
  };
  const loop = (now) => { frame = 0; const dt = Math.min(0.05, (now - last) / 1000 || 0.016); last = now; step(dt); draw(); wake(); };
  const wake = () => { if (ready && !still && visible && !dead && !document.hidden && !frame) frame = requestAnimationFrame(loop); };
  // 고른 것이 바뀌면 부른다. 바뀌는 동안만 그림자를 다시 그린다.
  const touch = () => { shade = 1.6; if (!ready) return; if (still) { for (let i = 0; i < 50; i++) step(0.05); draw(); } else wake(); };
  canvas.addEventListener('pointerdown', (e) => { drag = { x: e.clientX, y: e.clientY, yaw: wantYaw, pitch: wantPitch, id: e.pointerId }; if (e.pointerType === 'mouse') canvas.setPointerCapture(e.pointerId); });
  canvas.addEventListener('pointermove', (e) => {
    const r = canvas.getBoundingClientRect();
    if (drag && drag.id === e.pointerId) { wantYaw = Math.max(limits[0], Math.min(limits[1], drag.yaw - (e.clientX - drag.x) / r.width * 1.3)); if (e.pointerType === 'mouse') wantPitch = Math.max(limits[2], Math.min(limits[3], drag.pitch + (e.clientY - drag.y) / r.height * 0.6)); if (still) { for (let i = 0; i < 20; i++) step(0.05); draw(); } }
    else if (e.pointerType === 'mouse' && !still) { hoverX = -((e.clientX - r.left) / r.width - 0.5) * 2; hoverY = ((e.clientY - r.top) / r.height - 0.5) * 2; }
  });
  for (const t of ['pointerup', 'pointercancel', 'lostpointercapture']) canvas.addEventListener(t, () => { drag = null; });
  canvas.addEventListener('webglcontextlost', () => { dead = true; if (onLost) onLost(); });
  document.addEventListener('visibilitychange', () => { last = performance.now(); wake(); });
  const go = (skip) => { merge(skip); ready = true; new IntersectionObserver(([e]) => { visible = e.isIntersecting; last = performance.now(); wake(); }).observe(canvas); new ResizeObserver(resize).observe(canvas); resize(); touch(); };
  return { scene, camera, renderer, mat, add, box, soft, cyl, ball, cone, lathe, tube, paint, glow, halo, leaf, many, foliage, person, walk, rnd, go, touch, jump(s) { for (let i = 0; i < s * 20; i++) step(0.05); draw(); }, info: renderer.info };
}
export { PlaneGeometry };
