import { mkdirSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { Builder, By, until } from "selenium-webdriver";
import chrome from "selenium-webdriver/chrome.js";

export const BASE_URL = (process.env.E2E_BASE_URL ?? "http://127.0.0.1:3000").replace(/\/$/, "");
export const TIMEOUT = Number(process.env.E2E_TIMEOUT_MS ?? 20000);

const CAPTURAS = join(dirname(fileURLToPath(import.meta.url)), "reports", "capturas");

export async function crearNavegador() {
  const opciones = new chrome.Options();
  if (process.env.E2E_HEADLESS !== "0") opciones.addArguments("--headless=new");
  opciones.addArguments(
    "--window-size=1366,900",
    "--no-sandbox",
    "--disable-dev-shm-usage",
    "--lang=es-MX",
  );
  opciones.setUserPreferences({ "intl.accept_languages": "es-MX,es" });
  const driver = await new Builder().forBrowser("chrome").setChromeOptions(opciones).build();
  await driver.manage().setTimeouts({ pageLoad: 60000 });
  await driver.get(`${BASE_URL}/favicon.ico`);
  await driver.manage().addCookie({ name: "charbook_locale", value: "es", path: "/" });
  return driver;
}

export async function abrir(driver, ruta) {
  await driver.get(BASE_URL + ruta);
}

function literal(texto) {
  if (!texto.includes('"')) return `"${texto}"`;
  if (!texto.includes("'")) return `'${texto}'`;
  return `concat("${texto.replaceAll('"', `", '"', "`)}")`;
}

export async function textoPagina(driver) {
  return driver.findElement(By.css("body")).getText();
}

export async function esperarTexto(driver, texto, timeout = TIMEOUT) {
  await driver.wait(
    async () => (await textoPagina(driver)).includes(texto),
    timeout,
    `No apareció el texto "${texto}" en ${await driver.getCurrentUrl()}`,
  );
}

export async function esperarUrl(driver, fragmento, timeout = TIMEOUT) {
  await driver.wait(until.urlContains(fragmento), timeout, `La URL no llegó a contener "${fragmento}"`);
}

export async function esperarVisible(driver, localizador, timeout = TIMEOUT) {
  const elemento = await driver.wait(until.elementLocated(localizador), timeout, `No se encontró ${localizador}`);
  await driver.wait(until.elementIsVisible(elemento), timeout);
  return elemento;
}

export async function escribir(driver, placeholder, valor) {
  const campo = await esperarVisible(driver, By.css(`input[placeholder=${literal(placeholder)}]`));
  await campo.clear();
  await campo.sendKeys(valor);
  return campo;
}

export function porTexto(etiqueta, texto) {
  return By.xpath(`//${etiqueta}[normalize-space(.)=${literal(texto)}]`);
}

export async function clicBoton(driver, texto) {
  const boton = await esperarVisible(driver, porTexto("button", texto));
  await driver.wait(until.elementIsEnabled(boton), TIMEOUT, `El botón "${texto}" sigue deshabilitado`);
  await boton.click();
}

export async function clicEnlace(driver, texto) {
  const enlace = await esperarVisible(driver, porTexto("a", texto));
  await driver.executeScript("arguments[0].scrollIntoView({block: 'center'})", enlace);
  await enlace.click();
}

export async function clicHasta(driver, localizador, aparece, intentos = 5) {
  for (let i = 1; ; i++) {
    const elemento = await esperarVisible(driver, localizador);
    await driver.executeScript("arguments[0].scrollIntoView({block: 'center'})", elemento);
    await elemento.click();
    try {
      return await esperarVisible(driver, aparece, 3000);
    } catch (error) {
      if (i >= intentos) throw error;
    }
  }
}

export async function esperarUrlExacta(driver, ruta, timeout = TIMEOUT) {
  await driver.wait(until.urlIs(BASE_URL + ruta), timeout, `La URL no llegó a ${BASE_URL + ruta}`);
}

export function correoUnico(prefijo = "e2e") {
  return `${prefijo}.${Date.now()}.${Math.floor(Math.random() * 1e6)}@pruebas.charbook.test`;
}

export const CONTRASENA = "Prueba12345";
export const MENU_USUARIO = By.css('button[aria-label="Menú de usuario"]');

export async function registrarLector(driver, nombre = "Prueba E2E") {
  const correo = correoUnico();
  await abrir(driver, "/registrarse");
  await escribir(driver, "Tu nombre público", nombre);
  await escribir(driver, "tucorreo@ejemplo.com", correo);
  await escribir(driver, "Contraseña (mín. 8, letras y números)", CONTRASENA);
  await escribir(driver, "Repite la contraseña", CONTRASENA);
  const casilla = await esperarVisible(driver, By.css('form input[type="checkbox"]'));
  if (!(await casilla.isSelected())) await casilla.click();
  await clicBoton(driver, "Crear cuenta");
  await esperarVisible(driver, MENU_USUARIO);
  await esperarUrlExacta(driver, "/");
  return correo;
}

export async function iniciarSesion(driver, correo, contrasena = CONTRASENA) {
  await abrir(driver, "/login");
  await escribir(driver, "tucorreo@ejemplo.com", correo);
  await escribir(driver, "Contraseña", contrasena);
  await clicBoton(driver, "Entrar");
}

export function opcionMenu(texto) {
  return By.xpath(`//*[@role="menuitem"][normalize-space(.)=${literal(texto)}]`);
}

export async function cerrarSesion(driver) {
  const opcion = await clicHasta(driver, MENU_USUARIO, opcionMenu("Cerrar sesión"));
  await opcion.click();
  await esperarVisible(driver, By.css('header a[href="/login"]'));
}

export function conCaptura(obtenerDriver, prueba) {
  return async (t) => {
    try {
      await prueba(t);
    } catch (error) {
      const driver = obtenerDriver();
      if (driver) {
        try {
          mkdirSync(CAPTURAS, { recursive: true });
          const nombre = t.name.replace(/[^a-z0-9áéíóúñ]+/gi, "-").toLowerCase();
          writeFileSync(join(CAPTURAS, `${nombre}.png`), await driver.takeScreenshot(), "base64");
        } catch {}
      }
      throw error;
    }
  };
}
