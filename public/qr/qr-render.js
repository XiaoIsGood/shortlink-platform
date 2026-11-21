/* 共用本地二维码绘制与高清导出。依赖随插件交付的 qrcode-generator UTF-8。 */
(function () {
  'use strict';
  const sizes = [256, 512, 1024, 2048, 4096];
  const levels = ['M', 'Q', 'H'];

  function fail(code, message) {
    const error = new Error(message);
    error.code = code;
    return error;
  }

  function render(text, options = {}) {
    if (typeof text !== 'string' || !text.trim()) {
      throw fail('EMPTY_CONTENT', '请输入网址或文字。');
    }
    if (new TextEncoder().encode(text).length > 1200) {
      throw fail('CONTENT_TOO_LONG', '内容超过 1200 UTF-8 字节，请缩短文字或先转换成短链。');
    }
    const size = options.size === undefined ? 2048 : Number(options.size);
    const level = options.level === undefined ? 'M' : options.level;
    if (!sizes.includes(size) || !levels.includes(level)) {
      throw fail('INVALID_OPTIONS', '二维码尺寸或容错等级无效，请重新选择。');
    }
    if (typeof window.qrcode !== 'function') {
      throw fail('COMPONENT_UNAVAILABLE', '二维码组件未能加载，请刷新页面后重试。');
    }
    let qr;
    try {
      qr = window.qrcode(0, level);
      qr.addData(text, 'Byte');
      qr.make();
    } catch {
      throw fail('ENCODING_FAILED', '无法生成二维码，请缩短内容或降低容错等级后重试。');
    }
    const count = qr.getModuleCount();
    const cellSize = Math.floor(size / (count + 8));
    if (cellSize < 2) {
      throw fail('SIZE_TOO_SMALL', '当前内容较多，请选择更大的图片尺寸后重新生成。');
    }
    const canvas = options.canvas || document.createElement('canvas');
    canvas.width = size;
    canvas.height = size;
    const context = canvas.getContext('2d');
    if (!context) throw fail('CANVAS_UNAVAILABLE', '当前浏览器无法绘制二维码，请换用其他浏览器。');
    context.imageSmoothingEnabled = false;
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, size, size);
    context.fillStyle = '#111827';
    // 整数模块直接绘制到目标分辨率，不放大小图；居中留出至少四模块白边。
    const offset = Math.floor((size - count * cellSize) / 2);
    const svgSize = count + 8;
    const paths = [];
    for (let row = 0; row < count; row += 1) {
      for (let col = 0; col < count; col += 1) {
        if (qr.isDark(row, col)) {
          context.fillRect(offset + col * cellSize, offset + row * cellSize, cellSize, cellSize);
          paths.push(`M${col + 4},${row + 4}h1v1h-1z`);
        }
      }
    }
    // 不嵌入原文、URL、外部引用或可执行内容，只输出安全整数路径。
    const svg =
      `<?xml version="1.0" encoding="UTF-8"?>\n` +
      `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${svgSize} ${
        svgSize
      }" shape-rendering="crispEdges">` +
      `<rect width="100%" height="100%" fill="#ffffff"/>` +
      `<path d="${paths.join('')}" fill="#111827"/></svg>`;
    return { canvas, svg, size, text, level };
  }

  function downloadBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.setTimeout(function () {
      URL.revokeObjectURL(url);
    }, 1000);
  }

  function toPngBlob(result) {
    return new Promise(function (resolve, reject) {
      if (!result || !result.canvas) {
        reject(fail('NO_QR_CODE', '请先生成二维码。'));
        return;
      }
      result.canvas.toBlob(function (blob) {
        if (blob) resolve(blob);
        else reject(fail('PNG_EXPORT_FAILED', 'PNG 导出失败，请重试或下载 SVG。'));
      }, 'image/png');
    });
  }

  async function downloadPng(
    result,
    filename = 'qrcode.png',
    isCurrent = function () {
      return true;
    }
  ) {
    const blob = await toPngBlob(result);
    if (!isCurrent()) return false;
    downloadBlob(blob, filename);
    return true;
  }

  function downloadSvg(result, filename = 'qrcode.svg') {
    if (!result || !result.svg) throw fail('NO_QR_CODE', '请先生成二维码。');
    downloadBlob(new Blob([result.svg], { type: 'image/svg+xml;charset=utf-8' }), filename);
  }

  window.MZQRCode = Object.freeze({ render, toPngBlob, downloadBlob, downloadPng, downloadSvg });
})();
