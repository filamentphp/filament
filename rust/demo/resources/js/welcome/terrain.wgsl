struct Params {
  resolution: vec2f,
  time: f32,
  intro: f32,
  pixelRatio: f32,
  aspect: f32,
  columns: f32,
  rows: f32,
}

@group(0) @binding(0) var<uniform> params: Params;

const WIDTH = 34.0;
const DEPTH = 34.0;
const NEAR = 0.6;
const SPEED = 0.55;
const CAMERA_Y = 2.6;
const PITCH = 0.2;
const FOCAL = 1.6;
const RED = vec3f(0.961, 0.188, 0.012);
const EMBER = vec3f(0.55, 0.09, 0.03);

fn hash(p: vec2f) -> f32 {
  return fract(sin(dot(p, vec2f(127.1, 311.7))) * 43758.5453);
}

fn noise(p: vec2f) -> f32 {
  let i = floor(p);
  let f = fract(p);
  let u = f * f * (3.0 - 2.0 * f);
  return mix(
    mix(hash(i), hash(i + vec2f(1.0, 0.0)), u.x),
    mix(hash(i + vec2f(0.0, 1.0)), hash(i + vec2f(1.0, 1.0)), u.x),
    u.y,
  );
}

// Ridged fractal noise: sharp crests, soft valleys.
fn ridges(p: vec2f) -> f32 {
  var sum = 0.0;
  var amplitude = 0.5;
  var q = p;
  for (var i = 0; i < 4; i++) {
    let n = 1.0 - abs(noise(q) * 2.0 - 1.0);
    sum += n * n * amplitude;
    q = q * 2.03 + vec2f(17.0, 9.0);
    amplitude *= 0.5;
  }
  return sum;
}

struct VertexOut {
  @builtin(position) position: vec4f,
  @location(0) local: vec2f,
  @location(1) color: vec3f,
  @location(2) alpha: f32,
}

@vertex fn vs_main(@builtin(vertex_index) vertex: u32, @builtin(instance_index) instance: u32) -> VertexOut {
  var quad = array<vec2f, 6>(
    vec2f(-1.0, -1.0), vec2f(1.0, -1.0), vec2f(-1.0, 1.0),
    vec2f(-1.0, 1.0), vec2f(1.0, -1.0), vec2f(1.0, 1.0),
  );
  let corner = quad[vertex];

  let column = f32(instance % u32(params.columns));
  let row = f32(instance / u32(params.columns));
  let jitter = vec2f(hash(vec2f(column, row)), hash(vec2f(row, column))) - 0.5;
  let travel = params.time * SPEED;

  let x = ((column + jitter.x) / params.columns - 0.5) * WIDTH;
  let z = fract(((row + jitter.y) / params.rows * DEPTH - travel) / DEPTH) * DEPTH + NEAR;
  let ground = vec2f(x, z + travel);

  // Low in the middle so the card sits in a valley, mountains toward the sides.
  let sides = smoothstep(1.5, 13.0, abs(x));
  let crest = ridges(ground * 0.16);
  let y = (crest * (0.7 + sides * 4.6) + sides * 1.6) * params.intro;

  // Camera at (0, CAMERA_Y, 0), looking down +z and pitched toward the ground.
  let relative = vec3f(x, y - CAMERA_Y, z);
  let depth = relative.z * cos(PITCH) - relative.y * sin(PITCH);
  let up = relative.y * cos(PITCH) + relative.z * sin(PITCH);
  let ndc = vec2f(relative.x * FOCAL / params.aspect, up * FOCAL) / depth;

  let far = 1.0 - smoothstep(DEPTH * 0.45, DEPTH, z);
  let near = smoothstep(NEAR + 1.0, NEAR + 9.0, z);
  let height = clamp(crest * 1.25, 0.0, 1.0);

  var out: VertexOut;
  out.local = corner;
  out.color = mix(EMBER, RED, smoothstep(0.2, 0.7, height));
  out.alpha = far * near * (0.45 + height * 0.55) * params.intro;

  let size = clamp(11.0 / depth, 0.9, 3.6) * params.pixelRatio;

  out.position = vec4f(ndc + corner * size / params.resolution, 0.0, 1.0);

  if (depth <= 0.1) {
    out.position = vec4f(2.0, 2.0, 0.0, 1.0);
  }
  return out;
}

@fragment fn fs_main(in: VertexOut) -> @location(0) vec4f {
  let alpha = (1.0 - smoothstep(0.55, 1.0, length(in.local))) * in.alpha;
  return vec4f(in.color * alpha, alpha);
}
