const canvas = document.getElementById('panorama');
const preview = document.getElementById('panoramaImage');
const status = document.getElementById('tourStatus');
const buttons = [...document.querySelectorAll('.tour__btn')];

function createPanoramaRenderer() {
  const gl = canvas.getContext('webgl', { alpha: false });
  if (!gl) return null;

  function compile(type, source) {
    const shader = gl.createShader(type);
    gl.shaderSource(shader, source);
    gl.compileShader(shader);
    if (!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) {
      throw new Error(gl.getShaderInfoLog(shader));
    }
    return shader;
  }

  const program = gl.createProgram();
  gl.attachShader(program, compile(gl.VERTEX_SHADER, `
    attribute vec2 position;
    varying vec2 screen;
    void main() {
      screen = position;
      gl_Position = vec4(position, 0.0, 1.0);
    }
  `));
  gl.attachShader(program, compile(gl.FRAGMENT_SHADER, `
    precision mediump float;
    varying vec2 screen;
    uniform sampler2D panorama;
    uniform vec3 camera;
    void main() {
      vec3 ray = normalize(vec3(screen.x * camera.z, screen.y, 1.5));
      float cp = cos(camera.y);
      float sp = sin(camera.y);
      vec3 direction = vec3(ray.x, cp * ray.y + sp * ray.z, cp * ray.z - sp * ray.y);
      float longitude = atan(direction.x, direction.z) + camera.x;
      float latitude = asin(clamp(direction.y, -1.0, 1.0));
      vec2 uv = vec2(fract(0.5 + longitude / 6.2831853), 0.5 - latitude / 3.1415927);
      gl_FragColor = texture2D(panorama, uv);
    }
  `));
  gl.linkProgram(program);
  if (!gl.getProgramParameter(program, gl.LINK_STATUS)) {
    throw new Error(gl.getProgramInfoLog(program));
  }

  gl.useProgram(program);
  gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
  gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 1, -1, -1, 1, 1, 1]), gl.STATIC_DRAW);
  const position = gl.getAttribLocation(program, 'position');
  gl.enableVertexAttribArray(position);
  gl.vertexAttribPointer(position, 2, gl.FLOAT, false, 0, 0);

  gl.bindTexture(gl.TEXTURE_2D, gl.createTexture());
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
  gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);

  const camera = gl.getUniformLocation(program, 'camera');
  return {
    load(image) {
      gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, image);
      return gl.getError() === gl.NO_ERROR;
    },
    draw(yaw, pitch) {
      const ratio = Math.min(window.devicePixelRatio || 1, 2);
      const width = Math.max(1, Math.round(canvas.clientWidth * ratio));
      const height = Math.max(1, Math.round(canvas.clientHeight * ratio));
      if (canvas.width !== width || canvas.height !== height) {
        canvas.width = width;
        canvas.height = height;
      }
      gl.viewport(0, 0, width, height);
      gl.uniform3f(camera, yaw, pitch, width / height);
      gl.drawArrays(gl.TRIANGLE_STRIP, 0, 4);
    },
  };
}

let renderer;
try {
  renderer = createPanoramaRenderer();
} catch {
  renderer = null;
}

let yaw = 0;
let pitch = 0;
let drag;
let loadSequence = 0;

function draw() {
  if (!canvas.hidden) renderer?.draw(yaw, pitch);
}

function showPreview() {
  canvas.hidden = true;
  preview.hidden = false;
  status.textContent = 'Интерактивный обзор недоступен. Показана фотография панорамы.';
  document.getElementById('tourHelp').hidden = true;
}

async function selectPanorama(button) {
  const sequence = ++loadSequence;
  status.textContent = 'Загрузка панорамы…';
  const image = new Image();
  image.src = 'images/panorama/demo-' + button.dataset.pano + '.jpg';
  try {
    await image.decode();
  } catch {
    if (sequence === loadSequence) status.textContent = 'Панорама не загрузилась. Попробуйте ещё раз.';
    return;
  }
  if (sequence !== loadSequence) return;

  buttons.forEach(option => option.setAttribute('aria-pressed', String(option === button)));
  preview.src = image.src;
  preview.alt = 'Панорама: ' + button.textContent;
  if (!renderer?.load(image)) {
    showPreview();
    return;
  }

  yaw = 0;
  pitch = 0;
  canvas.hidden = false;
  preview.hidden = true;
  status.textContent = button.textContent;
  draw();
}

function rotate(horizontal, vertical) {
  yaw = (yaw + horizontal) % (2 * Math.PI);
  pitch = Math.max(-1.25, Math.min(1.25, pitch + vertical));
  draw();
}

canvas.addEventListener('keydown', event => {
  const movement = {
    ArrowLeft: [-0.12, 0], ArrowRight: [0.12, 0],
    ArrowUp: [0, 0.12], ArrowDown: [0, -0.12],
  }[event.key];
  if (!movement) return;
  event.preventDefault();
  rotate(...movement);
});
canvas.addEventListener('pointerdown', event => {
  if (!event.isPrimary || event.button !== 0) return;
  drag = { id: event.pointerId, x: event.clientX, y: event.clientY };
  canvas.setPointerCapture(event.pointerId);
});
canvas.addEventListener('pointermove', event => {
  if (drag?.id !== event.pointerId) return;
  rotate((drag.x - event.clientX) / 180, (event.clientY - drag.y) / 180);
  drag.x = event.clientX;
  drag.y = event.clientY;
});
canvas.addEventListener('lostpointercapture', () => { drag = undefined; });
canvas.addEventListener('webglcontextlost', () => {
  renderer = null;
  showPreview();
});
window.addEventListener('resize', draw);
buttons.forEach(button => button.addEventListener('click', () => selectPanorama(button)));
selectPanorama(buttons[0]);
