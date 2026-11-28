import type { MetadataRoute } from "next";
import { INDEXING_ENABLED, SITE_URL } from "@/lib/site";

export default function robots(): MetadataRoute.Robots {
  if (!INDEXING_ENABLED) {
    return { rules: [{ userAgent: "*", disallow: "/" }] };
  }

  return {
    rules: [
      {
        userAgent: "*",
        allow: "/",
        disallow: [
          "/admin",
          "/studio",
          "/ajustes",
          "/api/",
          "/auth/",
          "/biblioteca",
          "/monedas",
          "/mensajes",
          "/notificaciones",
          "/mi-solicitud",
          "/solicitud-creador",
          "/verificacion",
          "/recuperar-contrasena",
          "/terminos/versiones",
          "/privacidad/versiones",
          "/cookies/versiones",
        ],
      },
    ],
    sitemap: `${SITE_URL}/sitemap.xml`,
    host: SITE_URL,
  };
}
