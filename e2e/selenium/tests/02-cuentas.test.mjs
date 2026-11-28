import assert from "node:assert/strict";
import { after, before, describe, it } from "node:test";
import { By } from "selenium-webdriver";
import {
  BASE_URL,
  MENU_USUARIO,
  abrir,
  cerrarSesion,
  clicBoton,
  conCaptura,
  crearNavegador,
  esperarTexto,
  esperarUrlExacta,
  esperarVisible,
  escribir,
  iniciarSesion,
  registrarLector,
} from "../helpers.mjs";

describe("Cuentas de usuario", () => {
  let driver;
  let correo;
  const caso = (fn) => conCaptura(() => driver, fn);

  before(async () => {
    driver = await crearNavegador();
  });

  after(async () => {
    await driver?.quit();
  });

  it("un visitante se registra como lector y queda con sesión iniciada", caso(async () => {
    correo = await registrarLector(driver);
    assert.equal(await driver.getCurrentUrl(), `${BASE_URL}/`);
    await esperarTexto(driver, "¡Bienvenid@, Prueba E2E!");
  }));

  it("el lector cierra sesión desde el menú de usuario", caso(async () => {
    await cerrarSesion(driver);
    assert.equal((await driver.findElements(MENU_USUARIO)).length, 0);
  }));

  it("el inicio de sesión rechaza una contraseña incorrecta", caso(async () => {
    await iniciarSesion(driver, correo, "ContrasenaMala999");
    await esperarTexto(driver, "Credenciales inválidas.");
    assert.match(await driver.getCurrentUrl(), /\/login/);
  }));

  it("el lector inicia sesión con su cuenta", caso(async () => {
    await iniciarSesion(driver, correo);
    await esperarVisible(driver, MENU_USUARIO);
    await esperarUrlExacta(driver, "/");
    await esperarTexto(driver, "¡Hola, Prueba E2E!");
  }));

  it("la sesión se conserva al recargar la página", caso(async () => {
    await driver.navigate().refresh();
    await esperarVisible(driver, MENU_USUARIO);
  }));

  it("la biblioteca pide iniciar sesión a un visitante", caso(async () => {
    await cerrarSesion(driver);
    await abrir(driver, "/biblioteca");
    await esperarTexto(driver, "Tu biblioteca personal");
    await esperarVisible(driver, By.css('a[href="/login?from=/biblioteca"]'));
  }));

  it("la recuperación de contraseña envía un código al correo registrado", caso(async () => {
    await abrir(driver, "/recuperar-contrasena");
    await esperarTexto(driver, "Recuperar contraseña");
    await escribir(driver, "tucorreo@ejemplo.com", correo);
    await clicBoton(driver, "Enviar código");
    await esperarVisible(driver, By.css('input[placeholder="000000"]'));
    await esperarVisible(driver, By.css('input[placeholder="Nueva contraseña"]'));
  }));
});
