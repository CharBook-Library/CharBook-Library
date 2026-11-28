import assert from "node:assert/strict";
import { after, before, describe, it } from "node:test";
import { By } from "selenium-webdriver";
import { abrir, conCaptura, crearNavegador, esperarVisible } from "../helpers.mjs";
import {
  PAGINAS,
  PANTALLAS,
  contrasteControles,
  desbordeHorizontal,
  esperarCargaVisual,
  textosEncimados,
  usarPantalla,
} from "../uit.mjs";

async function abrirPagina(driver, ruta) {
  await abrir(driver, ruta);
  await esperarVisible(driver, By.css("h1"));
  await esperarCargaVisual(driver);
}

for (const pantalla of PANTALLAS) {
  describe(`UIT en ${pantalla.nombre} (${pantalla.ancho}×${pantalla.alto})`, () => {
    let driver;
    const caso = (fn) => conCaptura(() => driver, fn);

    before(async () => {
      driver = await crearNavegador();
      await usarPantalla(driver, pantalla);
    });

    after(async () => {
      await driver?.quit();
    });

    it(`${pantalla.nombre} · navegación y acceso a la cuenta dentro de la pantalla`, caso(async () => {
      await abrirPagina(driver, "/");
      const dentro = (selector) =>
        driver.executeScript(
          `return [...document.querySelectorAll(arguments[0])].some((el) => {
            const r = el.getBoundingClientRect();
            return el.checkVisibility() && r.width > 0 && r.left >= 0 && r.right <= document.documentElement.clientWidth;
          });`,
          selector,
        );
      const barraInferior = await dentro('nav.fixed.bottom-0 a[href="/catalogo"]');
      const menuSuperior = await dentro('header nav a[href="/catalogo"]');
      assert.ok(barraInferior || menuSuperior, "No hay navegación visible hacia el catálogo");
      assert.ok(!(barraInferior && menuSuperior), "Se muestran dos menús de navegación a la vez");
      assert.ok(await dentro('header a[href="/login"]'), "El acceso a Iniciar sesión queda fuera de la pantalla");
    }));

    for (const pagina of PAGINAS) {
      it(`${pantalla.nombre} · ${pagina.nombre}: sin desborde horizontal ni textos encimados`, caso(async () => {
        await abrirPagina(driver, pagina.ruta);
        const desborde = await desbordeHorizontal(driver);
        const choques = await textosEncimados(driver);
        const problemas = [];
        if (desborde) problemas.push(`Desborde horizontal: ${JSON.stringify(desborde)}`);
        if (choques.length) problemas.push(`Textos encimados: ${choques.join(" | ")}`);
        assert.deepEqual(problemas, [], problemas.join("\n"));
      }));
    }
  });
}

describe("Contraste AA de botones y controles", () => {
  let driver;
  const caso = (fn) => conCaptura(() => driver, fn);

  before(async () => {
    driver = await crearNavegador();
  });

  after(async () => {
    await driver?.quit();
  });

  for (const pantalla of PANTALLAS.filter((p) => ["móvil", "escritorio"].includes(p.nombre))) {
    for (const pagina of PAGINAS) {
      it(`${pantalla.nombre} · ${pagina.nombre}`, caso(async (t) => {
        await usarPantalla(driver, pantalla);
        await abrirPagina(driver, pagina.ruta);
        const { fallas, revisados, sinDecidir } = await contrasteControles(driver);
        t.diagnostic(`${revisados} controles revisados; ${sinDecidir} sin decidir por fondo de imagen o degradado`);
        assert.deepEqual(fallas, [], `Controles sin contraste AA:\n${fallas.join("\n")}`);
      }));
    }
  }
});
