# Manual de Despliegue - CharBook Library

## Requisitos previos
- PHP >= 8.2
- Composer
- Node.js y npm (para el frontend)
- Base de datos PostgreSQL
- Git

## Pasos para el despliegue local
1. Clonar el repositorio: `git clone https://github.com/CharBook-Library/CharBook-Library.git`
2. Entrar al directorio: `cd CharBook-Library`
3. Instalar dependencias de PHP: `composer install`
4. Copiar el archivo de entorno: `cp .env.example .env`
5. Generar la clave de la aplicación: `php artisan key:generate`
6. Configurar la base de datos en el archivo `.env`
7. Ejecutar las migraciones: `php artisan migrate`
8. Instalar dependencias de Node: `npm install`
9. Compilar assets: `npm run build`
10. Iniciar el servidor: `php artisan serve`

## Despliegue en Producción (Azure)
Se recomienda usar Azure App Service con una base de datos PostgreSQL.
- Configurar las variables de entorno en el portal de Azure.
- Usar el pipeline de CI/CD (GitHub Actions) para desplegar automáticamente desde la rama `main`.