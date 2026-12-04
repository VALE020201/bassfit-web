# Bassfit Perú — Documentación Técnica y Pruebas de Pasarela de Pagos (WooCommerce + Izipay V4)

## 1. Arquitectura Implementada (Sin Simulaciones)
- **Backend WordPress / WooCommerce:**
  - [bassfit-payments.php](file:///c:/Users/valer/Desktop/Bassfit/bassfit-headless/wordpress-backend/bassfit-payments.php) (`Bassfit_Izipay_Adapter` + `Bassfit_Payments_Manager`)
  - [bassfit-headless-rules.php](file:///c:/Users/valer/Desktop/Bassfit/bassfit-headless/wordpress-backend/bassfit-headless-rules.php)
  - [bassfit-inventory.php](file:///c:/Users/valer/Desktop/Bassfit/bassfit-headless/wordpress-backend/bassfit-inventory.php)
- **Frontend:** [index.html](file:///c:/Users/valer/Desktop/Bassfit/bassfit-headless/public/index.html)
- **Flujo Real de Tarjetas (Izipay MiCuentaWeb REST API V4):**
  1. El cliente selecciona **Tarjetas de Crédito / Débito** y hace clic en **Pagar con Tarjeta**.
  2. El backend (`/api/checkout`) valida stock en `Bassfit_Inventory`, crea el pedido en WooCommerce (`pending`), calcula el total en **PEN** (céntimos) desde el servidor (nunca desde el navegador) y solicita un `formToken` real a `https://api.micuentaweb.pe/api-payment/V4/Charge/CreatePayment` usando Basic Auth (`Código de Comercio : Secret Key`).
  3. El frontend carga el formulario oficial incrustado (`kr-payment-form.min.js`) con el `formToken` y `publicKey`.
  4. Al enviar la tarjeta, Izipay devuelve `kr-answer` y `kr-hash`, los cuales son enviados a `POST /api/payments/verify-izipay` (y también soportados en `POST /wp-json/bassfit/v1/webhooks/payments` para IPN).
  5. El backend verifica la firma **HMAC-SHA256** (`hash_equals`), valida moneda `PEN`, monto exacto e **idempotencia** (`_bassfit_last_tx_id`), y actualiza WooCommerce:
     - `PAID` → `payment_complete($tx_id)` (`processing`, sin duplicar descuento de stock porque `Bassfit_Inventory` ya marcó `set_stock_reduced(true)`).
     - `RUNNING` → `on-hold` (pendiente de confirmación bancaria).
     - `UNPAID` / `REFUSED` → `failed` (muestra error al cliente y no confirma como pagado).
     - `ABANDONED` → `cancelled`.
- **Pantalla de Confirmación y Seguimiento:**
  - Muestra `#PED-XXX`, resumen de productos (nombre, cantidad, precio unitario y total), método de pago, importe total, estado del pago, ID de transacción y barra de 4 pasos (**Recibido → Pago confirmado → Preparando pedido → Enviado**), editable desde el metabox **"Transacción y Seguimiento Bassfit"** en WooCommerce → Pedidos.
  - **Sin comprobante por WhatsApp para pagos con tarjeta:** Los pagos online no piden enviar comprobante por WhatsApp; el flujo tradicional de compra por WhatsApp sigue intacto como alternativa.

---

## 2. Resultados de Verificación Ejecutados en Vivo (`https://bassfitperu.com`)
| Prueba | Resultado | Detalle |
|---|---|---|
| Registro de rutas REST (`/wp-json/bassfit/v1`) | **Aprobado** | Activas `/payment-methods`, `/payments/verify-izipay`, `/webhooks/payments`, `/orders/status`, `/checkout`, `/catalog` |
| Rechazo de confirmación falsa (`POST /api/payments/verify-izipay` con `krHash` inválido) | **Aprobado (HTTP 401)** | Rechazado con `"Firma criptográfica inválida (kr-hash)."` |
| Protección de privacidad de pedidos (`GET /api/orders/status` con `orderKey` inválido) | **Aprobado (HTTP 404)** | Bloquea consulta sin `orderKey` válido |
| Apertura del carrito en navegador real (Edge Headless) | **Aprobado** | Sin errores en consola (`rootLen: 103857`) |
| Pruebas con tarjetas Sandbox de Izipay (Aprobado / Rechazado / Pendiente / Cancelado) | **Bloqueado por falta de credenciales Sandbox del proveedor** | No se simularon pagos. Requiere que el cliente ingrese sus credenciales de Sandbox de Izipay en **WordPress → Pasarela de pago** |

---

## 3. Qué Depende del Proveedor / Cliente para Probar y Activar en Sandbox y Producción
1. **Credenciales de Izipay Back Office Vendedor (Sandbox primero, luego Producción):**
   - `Código de Comercio / Username`
   - `Public Key` (`krypton-client`)
   - `Password / Secret Key API REST`
   - `Clave HMAC-SHA256` (`Webhook / kr-hash`)
2. **Configuración de URL IPN en el Back Office de Izipay:**
   - Registrar la URL de notificación: `https://bassfitperu.com/wp-json/bassfit/v1/webhooks/payments`
3. **Ejecución de las 4 pruebas en Sandbox (una vez ingresadas las credenciales):**
   - Probar con las **tarjetas oficiales de prueba de Izipay Sandbox** los 4 escenarios (`PAID`, `UNPAID/REFUSED`, `RUNNING`, `ABANDONED`) y verificar en **WooCommerce → Pedidos** los estados `processing`, `failed`, `on-hold` y `cancelled` junto con el inventario.
4. **Paso a Producción:**
   - Solo cuando las 4 pruebas en Sandbox estén verificadas y el cliente tenga sus claves reales de Producción, cambiar en **WordPress → Pasarela de pago** el campo **Modo** de `Sandbox` a `Producción` y pegar las claves reales.
