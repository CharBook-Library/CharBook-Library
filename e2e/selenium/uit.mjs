import AxeBuilder from "@axe-core/webdriverjs";

export const PANTALLAS = [
  { nombre: "móvil", ancho: 375, alto: 812, movil: true },
  { nombre: "tableta", ancho: 768, alto: 1024, movil: true },
  { nombre: "tableta horizontal", ancho: 1024, alto: 768, movil: true },
  { nombre: "escritorio", ancho: 1440, alto: 900, movil: false },
];

export const PAGINAS = [
  { nombre: "inicio", ruta: "/" },
  { nombre: "catálogo", ruta: "/catalogo" },
  { nombre: "ficha del libro", ruta: "/libro/don-quijote-de-la-mancha" },
  { nombre: "iniciar sesión", ruta: "/login" },
  { nombre: "registro", ruta: "/registrarse" },
];

export const CONTROLES = ["button", "a[href]", "input", "select", "textarea", "[role='button']", "[role='tab']"];

export async function usarPantalla(driver, pantalla) {
  await driver.sendDevToolsCommand("Emulation.setDeviceMetricsOverride", {
    width: pantalla.ancho,
    height: pantalla.alto,
    deviceScaleFactor: 1,
    mobile: pantalla.movil,
  });
}

export async function esperarCargaVisual(driver) {
  await driver.wait(
    () => driver.executeScript("return document.readyState === 'complete' && document.fonts.status === 'loaded'"),
    20000,
  );
  await driver.executeScript("return new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)))");
}

export async function desbordeHorizontal(driver) {
  return driver.executeScript(`
    const ancho = document.documentElement.clientWidth;
    const total = document.documentElement.scrollWidth;
    if (total <= ancho + 1) return null;
    const recorta = (el) => {
      for (let p = el.parentElement; p; p = p.parentElement) {
        const s = getComputedStyle(p);
        if (s.overflowX !== "visible" || s.position === "fixed") return true;
      }
      return false;
    };
    const culpables = [...document.body.querySelectorAll("*")]
      .filter((el) => el.getBoundingClientRect().right > ancho + 1 && !recorta(el))
      .slice(0, 5)
      .map((el) => el.tagName.toLowerCase() + (el.className && typeof el.className === "string" ? "." + el.className.trim().split(/\\s+/).slice(0, 3).join(".") : ""));
    return { ancho, total, culpables };
  `);
}

export async function textosEncimados(driver) {
  return driver.executeScript(`
    const fijo = (el) => {
      for (let p = el; p && p !== document.body; p = p.parentElement) {
        const pos = getComputedStyle(p).position;
        if (pos === "fixed" || pos === "sticky") return true;
      }
      return false;
    };
    const recortes = new Map();
    const caja = (el) => {
      if (recortes.has(el)) return recortes.get(el);
      let c = { x1: -Infinity, y1: -Infinity, x2: Infinity, y2: Infinity };
      for (let p = el; p && p !== document.documentElement; p = p.parentElement) {
        const s = getComputedStyle(p);
        if (s.overflowX !== "visible" || s.overflowY !== "visible" || s.clip !== "auto" || s.clipPath !== "none") {
          const r = p.getBoundingClientRect();
          c = { x1: Math.max(c.x1, r.left), y1: Math.max(c.y1, r.top), x2: Math.min(c.x2, r.right), y2: Math.min(c.y2, r.bottom) };
        }
      }
      recortes.set(el, c);
      return c;
    };
    const lineas = [];
    const recorrido = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let nodo = recorrido.nextNode(); nodo; nodo = recorrido.nextNode()) {
      const el = nodo.parentElement;
      if (!el || !nodo.textContent.trim()) continue;
      if (el.closest("script, style, noscript, svg, [aria-hidden='true'], [data-sonner-toaster]")) continue;
      if (!el.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
      if (fijo(el)) continue;
      const visible = caja(el);
      const rango = document.createRange();
      rango.selectNodeContents(nodo);
      for (const r of rango.getClientRects()) {
        const x1 = Math.max(r.left, visible.x1);
        const y1 = Math.max(r.top, visible.y1);
        const x2 = Math.min(r.right, visible.x2);
        const y2 = Math.min(r.bottom, visible.y2);
        if (x2 - x1 < 2 || y2 - y1 < r.height * 0.5) continue;
        lineas.push({ el, texto: nodo.textContent.trim().slice(0, 40), x1, y1, x2, y2 });
      }
    }
    const choques = [];
    for (let i = 0; i < lineas.length; i++) {
      for (let j = i + 1; j < lineas.length; j++) {
        const a = lineas[i];
        const b = lineas[j];
        if (a.el === b.el) continue;
        const ancho = Math.min(a.x2, b.x2) - Math.max(a.x1, b.x1);
        const alto = Math.min(a.y2, b.y2) - Math.max(a.y1, b.y1);
        if (ancho > 3 && alto > Math.min(a.y2 - a.y1, b.y2 - b.y1) * 0.4) {
          choques.push(a.texto + " ⟷ " + b.texto);
          if (choques.length >= 5) return choques;
        }
      }
    }
    return choques;
  `);
}

export async function contrasteControles(driver) {
  const resultado = await CONTROLES.reduce((axe, selector) => axe.include(selector), new AxeBuilder(driver))
    .withRules(["color-contrast"])
    .analyze();
  const fallas = resultado.violations.flatMap((v) =>
    v.nodes.map((n) => `${n.target.join(" ")} → ${n.any[0]?.message ?? v.help}`),
  );
  const sinDecidir = resultado.incomplete.reduce((total, v) => total + v.nodes.length, 0);
  return { fallas, revisados: resultado.passes.reduce((t, v) => t + v.nodes.length, 0) + fallas.length, sinDecidir };
}
