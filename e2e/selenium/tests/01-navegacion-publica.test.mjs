import assert from "node:assert/strict";
import { after, before, describe, it } from "node:test";
import { By, Key } from "selenium-webdriver";
import {
  abrir,
  clicHasta,
  conCaptura,
  crearNavegador,
  esperarTexto,
  esperarUrl,
  esperarVisible,
  escribir,
  textoPagina,
} from "../helpers.mjs";

const TARJETA_LIBRO = By.css('main a[href^="/libro/"]');

describe("Navegación pública", () => {
  let driver;
  const caso = (fn) => conCaptura(() => driver, fn);

  before(async () => {
    driver = await crearNavegador();
  });

  after(async () => {
    await driver?.quit();
  });

  it("la página de inicio carga con el encabezado y acceso al catálogo", caso(async () => {
    await abrir(driver, "/");
    assert.match(await driver.getTitle(), /CharBook/i);
    await esperarVisible(driver, By.css('header a[href="/catalogo"]'));
    await esperarVisible(driver, By.css('header a[href="/login"]'));
  }));

  it("el catálogo muestra los libros del acervo", caso(async () => {
    await abrir(driver, "/catalogo");
    await esperarTexto(driver, "Catálogo completo");
    await esperarVisible(driver, TARJETA_LIBRO);
    const tarjetas = await driver.findElements(TARJETA_LIBRO);
    assert.ok(tarjetas.length >= 6, `Se esperaban al menos 6 libros y hay ${tarjetas.length}`);
    assert.match(await textoPagina(driver), /\d+ libros/);
  }));

  it("la búsqueda del catálogo filtra los resultados", caso(async () => {
    await abrir(driver, "/catalogo");
    const buscador = await escribir(driver, "Buscar título, autor, ISBN...", "Hamlet");
    await buscador.sendKeys(Key.ENTER);
    await esperarUrl(driver, "search=Hamlet");
    await esperarTexto(driver, "Hamlet");
    const texto = await textoPagina(driver);
    assert.ok(!texto.includes("Orgullo y Prejuicio"), "La búsqueda no filtró los resultados");
  }));

  it("una búsqueda sin coincidencias muestra el estado vacío", caso(async () => {
    await abrir(driver, "/catalogo?search=zzzz-sin-coincidencias-e2e");
    await esperarTexto(driver, "Sin resultados");
  }));

  it("desde el catálogo se abre la ficha de un libro", caso(async () => {
    await abrir(driver, "/catalogo?search=Quijote");
    const titulo = await clicHasta(
      driver,
      By.css('a[href="/libro/don-quijote-de-la-mancha"]'),
      By.xpath('//h1[normalize-space(.)="Don Quijote de la Mancha"]'),
    );
    assert.ok(titulo);
    await esperarUrl(driver, "/libro/don-quijote-de-la-mancha");
  }));

  it("la ficha del libro muestra autor, sinopsis y opción de lectura", caso(async () => {
    await abrir(driver, "/libro/don-quijote-de-la-mancha");
    await esperarTexto(driver, "Miguel de Cervantes");
    await esperarTexto(driver, "ingenioso hidalgo");
    await esperarVisible(driver, By.xpath('//a[starts-with(normalize-space(.), "Leer")]'));
  }));

  it("desde la ficha se abre el lector del libro", caso(async (t) => {
    await abrir(driver, "/libro/don-quijote-de-la-mancha");
    const enlace = await esperarVisible(driver, By.xpath('//a[normalize-space(.)="Leer ahora"]'));
    await driver.executeScript("arguments[0].click()", enlace);
    await esperarUrl(driver, "/leer/don-quijote-de-la-mancha");

    let resultado;
    await driver.wait(async () => {
      const texto = await textoPagina(driver);
      if (texto.includes("No se pudo cargar el libro")) resultado = "aviso";
      else if (!texto.includes("Cargando libro") && (await driver.findElements(By.css("iframe"))).length > 0) resultado = "lector";
      return Boolean(resultado);
    }, 60000, "El lector no terminó de cargar ni mostró un aviso");

    if (resultado === "aviso") {
      t.diagnostic("La fuente externa del EPUB no respondió; el lector mostró su aviso controlado");
      await (await esperarVisible(driver, By.xpath('//*[self::a or self::button][normalize-space(.)="Volver al detalle"]'))).click();
      await esperarUrl(driver, "/libro/don-quijote-de-la-mancha");
    } else {
      await esperarVisible(driver, By.css('button[aria-label="Página siguiente"]'));
    }
  }));

  it("los Términos y la Política de Privacidad están disponibles", caso(async () => {
    await abrir(driver, "/terminos");
    await esperarTexto(driver, "Términos");
    await abrir(driver, "/privacidad");
    await esperarTexto(driver, "Privacidad");
  }));

  it("un libro inexistente muestra la página de no encontrado", caso(async () => {
    await abrir(driver, "/libro/libro-que-no-existe-e2e");
    await esperarTexto(driver, "Libro no encontrado");
    await esperarVisible(driver, By.xpath('//a[normalize-space(.)="Ver catálogo"]'));
  }));
});
