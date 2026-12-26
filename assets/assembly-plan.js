/*
 * Stefan 26.12.: added inside the sandboxed frame of an InteractiveHtmlBom plan in the step-by-step fitting. After the plan
 * has drawn itself: the parts list and the toolbar go, the side the marked parts sit on fills the frame, and the parts of
 * the current position (data-refs of this script tag) are highlighted as a click on their row would.
 */
(function () {
  'use strict';
  var refs = JSON.parse(document.currentScript.getAttribute('data-refs') || '[]').map(function (r) { return String(r).toLowerCase(); });
  var style = document.createElement('style');
  style.textContent = '#top, #toptoggle, #bomdiv, .gutter { display: none !important; } #canvasdiv { width: 100% !important; height: 100% !important; }';
  document.head.appendChild(style);
  var drawn = window.onload;
  window.onload = function (e) {
    if (drawn) {
      drawn(e);
    }
    var marked = [];
    pcbdata.footprints.forEach(function (fp, i) {
      if (refs.indexOf(String(fp.ref).toLowerCase()) >= 0) {
        marked.push(i);
      }
    });
    changeBomLayout('left-right');
    if (bomsplit) {
      bomsplit.destroy();
      bomsplit = null;
    }
    var back = marked.length > 0 && marked.every(function (i) { return pcbdata.footprints[i].layer === 'B'; });
    changeCanvasLayout(back ? 'B' : 'F');
    resizeAll();
    highlightedFootprints = marked;
    drawHighlights();
  };
}());
