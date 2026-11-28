import { after, before, describe, it } from "node:test";
import {
  MENU_USUARIO,
  abrir,
  clicHasta,
  conCaptura,
  crearNavegador,
  esperarTexto,
  esperarVisible,
  opcionMenu,
  porTexto,
  registrarLector,
} from "../helpers.mjs";

describe("Biblioteca del lector", () => {
  let driver;
  const caso = (fn) => conCaptura(() => driver, fn);

  before(async () => {
    driver = await crearNavegador();
    await registrarLector(driver);
  });

  after(async () => {
    await driver?.quit();
  });

  it("guardar un libro en favoritos lo agrega a Mi biblioteca", caso(async () => {
    await abrir(driver, "/libro/don-quijote-de-la-mancha");
    await esperarVisible(driver, MENU_USUARIO);
    await (await esperarVisible(driver, porTexto("button", "Añadir a favoritos"))).click();
    await esperarVisible(driver, porTexto("button", "En favoritos"));
    await esperarTexto(driver, "Añadido a favoritos");

    await abrir(driver, "/biblioteca");
    await esperarTexto(driver, "Tienes 1 libro en favoritos");
    await esperarTexto(driver, "Don Quijote de la Mancha");
  }));

  it("el lector marca un libro como «Quiero leer»", caso(async () => {
    await abrir(driver, "/libro/orgullo-y-prejuicio");
    await esperarVisible(driver, MENU_USUARIO);
    const opcion = await clicHasta(driver, porTexto("button", "Añadir a estantes"), opcionMenu("Quiero leer"));
    await opcion.click();
    await esperarTexto(driver, "Marcado como «Quiero leer»");
    await esperarVisible(driver, porTexto("button", "Quiero leer"));
  }));
});
