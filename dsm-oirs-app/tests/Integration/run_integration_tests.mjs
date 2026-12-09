import assert from 'node:assert/strict';

const BASE = 'http://127.0.0.1:8080';

class SessionClient {
  constructor() { this.cookie = ''; this.csrf = ''; }
  async req(method, path, body = null, extraHeaders = {}) {
    const headers = { ...extraHeaders };
    if (this.cookie) headers['Cookie'] = this.cookie;
    if (body !== null) headers['Content-Type'] = 'application/json';
    const res = await fetch(`${BASE}${path}`, {
      method,
      headers,
      body: body !== null ? JSON.stringify(body) : undefined,
    });
    const setCookie = res.headers.get('set-cookie');
    if (setCookie) this.cookie = setCookie.split(';')[0];
    const text = await res.text();
    let json = null;
    try { json = JSON.parse(text); } catch {}
    return { status: res.status, json, text, headers: res.headers };
  }
}

const results = [];
async function test(id, name, fn) {
  const start = Date.now();
  try {
    const detail = await fn();
    results.push({ id, name, status: 'APROBADO', ms: Date.now() - start, detail });
    console.log(`[PASS] ${id} - ${name} (${Date.now() - start}ms)\n       -> ${detail}`);
  } catch (err) {
    results.push({ id, name, status: 'FALLIDO', ms: Date.now() - start, detail: err.message });
    console.error(`[FAIL] ${id} - ${name}: ${err.message}`);
    process.exitCode = 1;
  }
}

console.log('=== EJECUCIÓN DE PROTOCOLO DE PRUEBAS DE INTEGRACIÓN, SEGURIDAD Y BD (ES3) ===');
console.log(`Fecha/Hora: ${new Date().toISOString()} | Target: ${BASE}\n`);

const citizen = new SessionClient();
let createdFolio = '';
let createdIdFolio = 0;

await test('CP-01.1', 'Ingreso OIRS web con CSRF válido, RUN Módulo 11 y persistencia', async () => {
  const csrfRes = await citizen.req('GET', '/api/csrf');
  assert.equal(csrfRes.status, 200);
  citizen.csrf = csrfRes.json.csrf_token;

  const res = await citizen.req('POST', '/api/oirs/solicitud', {
    tipo_solicitud: 'RECLAMO',
    id_establecimiento: 2,
    unidad_derivada: 'Farmacia',
    nombres_solicitante: 'Juan Andrés',
    apellidos_solicitante: 'Catrileo DEMO-01',
    run_solicitante: '16.204.912-7',
    email_solicitante: 'demo01@ejemplo.cl',
    autoriza_email: 1,
    descripcion_caso: 'Prueba de persistencia DEMO-01 en CESFAM Las Colinas.'
  }, { 'X-CSRF-Token': citizen.csrf });

  assert.equal(res.status, 201);
  assert.match(res.json.folio, /^PLC-OIRS-2026-\d{6}$/);
  createdFolio = res.json.folio;
  createdIdFolio = res.json.id_folio;

  const qRes = await citizen.req('GET', `/api/oirs/consulta?q=${createdFolio}`);
  assert.equal(qRes.status, 200);
  assert.equal(qRes.json.ticket.codigo_seguimiento, createdFolio);
  return `HTTP 201 -> Folio ${createdFolio} creado y recuperado desde MariaDB 10.11.`;
});

await test('CP-01.2', 'Rechazo de RUN inválido según Módulo 11 (escenario negativo)', async () => {
  const res = await citizen.req('POST', '/api/oirs/solicitud', {
    tipo_solicitud: 'RECLAMO',
    id_establecimiento: 2,
    nombres_solicitante: 'Test',
    apellidos_solicitante: 'Invalido',
    run_solicitante: '17.842.123-0',
    email_solicitante: 'a@b.cl',
    autoriza_email: 1,
    descripcion_caso: 'Debe ser rechazado'
  }, { 'X-CSRF-Token': citizen.csrf });

  assert.equal(res.status, 400);
  return `HTTP 400 -> ${res.json.error}`;
});

await test('CP-02', 'Cómputo de 15 días hábiles saltando feriado 12 de octubre 2026', async () => {
  const res = await citizen.req('POST', '/api/oirs/solicitud', {
    tipo_solicitud: 'CONSULTA',
    id_establecimiento: 2,
    nombres_solicitante: 'Verificacion',
    apellidos_solicitante: 'Plazos',
    run_solicitante: '12345678-5',
    email_solicitante: 'plazos@ejemplo.cl',
    autoriza_email: 1,
    descripcion_caso: 'Cómputo 15 días desde 2026-10-02',
    fecha_ingreso_simulada: '2026-10-02 10:00:00'
  }, { 'X-CSRF-Token': citizen.csrf });

  assert.equal(res.status, 201);
  assert.equal(res.json.fecha_limite_legal, '2026-10-26 23:59:59');
  return `Ingreso 2026-10-02 -> Límite exacto ${res.json.fecha_limite_legal} (salta 12 oct).`;
});

await test('CP-03.1', 'Encuesta anónima JWT disociada (JSON sin RUN ni IP)', async () => {
  const tok = await citizen.req('POST', '/api/encuesta/token', { id_establecimiento: 'CESFAM_LAS_COLINAS' });
  assert.equal(tok.status, 200);
  const jwt = tok.json.token_jwt;

  const sub = await citizen.req('POST', '/api/encuesta', {
    token_jwt: jwt,
    evaluacion: { trato_personal: 5, tiempo_espera: 3, infraestructura_limpieza: 4, claridad_indicaciones_medicas: 5 },
    comentarios: 'Evaluación anónima verificada CP-03'
  });
  assert.equal(sub.status, 201);
  const rawDoc = JSON.stringify(sub.json.documento).toLowerCase();
  assert.ok(!rawDoc.includes('run'));
  assert.ok(!rawDoc.includes('ip_origen'));
  assert.ok(!rawDoc.includes('id_folio'));

  // CP-03.2: Reutilización del mismo token JWT debe retornar HTTP 409 token_consumido
  const replay = await citizen.req('POST', '/api/encuesta', {
    token_jwt: jwt,
    evaluacion: { trato_personal: 1, tiempo_espera: 1, infraestructura_limpieza: 1, claridad_indicaciones_medicas: 1 },
    comentarios: 'Intento de voto duplicado'
  });
  assert.equal(replay.status, 409);
  assert.equal(replay.json.error, 'token_consumido');
  return `HTTP 201 (_id=${sub.json.documento._id}) sin RUN/IP; 2° envío con mismo JWT rechazado con HTTP 409 (token_consumido).`;
});

await test('CP-04.1', 'Seguridad: Bloqueo anti-CSRF sin token y acceso anónimo a bandeja (HTTP 403)', async () => {
  const noCsrf = await citizen.req('POST', '/api/oirs/solicitud', { tipo_solicitud: 'RECLAMO' });
  assert.equal(noCsrf.status, 403);

  const noAuth = await citizen.req('GET', '/api/oirs/bandeja');
  assert.equal(noAuth.status, 403);
  return `POST sin CSRF -> HTTP 403 | GET /api/oirs/bandeja sin sesión -> HTTP 403.`;
});

const localStaff = new SessionClient();
await test('CP-04.2', 'RBAC en Servidor: Encargado Local aislado a su centro (HTTP 403 en otro CESFAM)', async () => {
  const login = await localStaff.req('POST', '/api/auth/login', { username: 'rodrigo.oirs', password: 'DemoLocal2026!' });
  assert.equal(login.status, 200);
  localStaff.csrf = login.json.csrf_token;

  const bandeja = await localStaff.req('GET', '/api/oirs/bandeja');
  assert.equal(bandeja.status, 200);
  assert.ok(bandeja.json.tickets.every(t => t.nombre_centro === 'CESFAM Las Colinas'));

  // Intentar acceder a reporte comunal (exclusivo Dirección Comunal) -> 403
  const repComunal = await localStaff.req('GET', '/api/reportes/comunal');
  assert.equal(repComunal.status, 403);

  // Intentar derivar folio 4 (pertenece a CESFAM Padre Las Casas, id_establecimiento=1) -> 403
  const crossCenter = await localStaff.req('POST', '/api/oirs/derivar', {
    id_folio: 4,
    unidad_derivada: 'SOME'
  }, { 'X-CSRF-Token': localStaff.csrf });
  assert.equal(crossCenter.status, 403);
  return `Bandeja filtrada solo a Las Colinas (${bandeja.json.tickets.length} folios); /api/reportes/comunal -> HTTP 403; derivar folio de otro CESFAM -> HTTP 403.`;
});

await test('CP-05', 'Mitigación SQLi y XSS sobre endpoints públicos', async () => {
  const sqli = await citizen.req('GET', `/api/oirs/consulta?q=${encodeURIComponent("' OR '1'='1")}`);
  assert.equal(sqli.status, 404);

  const xss = await citizen.req('POST', '/api/oirs/solicitud', {
    tipo_solicitud: 'SUGERENCIA',
    id_establecimiento: 2,
    nombres_solicitante: '<b>Vecino</b>',
    apellidos_solicitante: 'Prueba',
    run_solicitante: '15326483-K',
    email_solicitante: 'xss@ejemplo.cl',
    autoriza_email: 1,
    descripcion_caso: '<script>alert("XSS")</script>Texto limpio seguro'
  }, { 'X-CSRF-Token': citizen.csrf });
  assert.equal(xss.status, 201);

  const checkXss = await citizen.req('GET', `/api/oirs/consulta?q=${xss.json.folio}`);
  assert.ok(!checkXss.json.ticket.descripcion_caso.includes('<script>'));
  return `SQLi "' OR '1'='1" -> HTTP 404 (consulta preparada); XSS "<script>" sanitizado -> "${checkXss.json.ticket.descripcion_caso}".`;
});

await test('CP-06', 'Cierre formal de expediente, congelamiento de semáforo y notificación Ley 21.180', async () => {
  const cerrar = await localStaff.req('POST', '/api/oirs/cerrar', {
    id_folio: createdIdFolio,
    resolucion_formal: 'Se entregó medicamento en domicilio y se reforzó ventanilla de Farmacia.'
  }, { 'X-CSRF-Token': localStaff.csrf });
  assert.equal(cerrar.status, 200);
  assert.equal(cerrar.json.notificacion.estado_envio, 'ENVIADO');

  const check = await citizen.req('GET', `/api/oirs/consulta?q=${createdFolio}`);
  assert.equal(check.json.ticket.estado_ticket, 'CERRADO');
  assert.equal(check.json.ticket.semaforo, 'CERRADO');
  return `Folio ${createdFolio} cerrado, semáforo congelado en CERRADO y notificación registrada (${cerrar.json.notificacion.estado_envio}).`;
});

await test('CP-07', 'Acceso Dirección Comunal DSM a reporte agregado e integridad bitácora SHA-256', async () => {
  const comunal = new SessionClient();
  const login = await comunal.req('POST', '/api/auth/login', { username: 'liset.comunal', password: 'DemoComunal2026!' });
  assert.equal(login.status, 200);

  const rep = await comunal.req('GET', '/api/reportes/comunal');
  assert.equal(rep.status, 200);
  assert.equal(rep.json.integridad_bitacora_sha256, true);
  return `HTTP 200 -> ${rep.json.indicadores_centros.length} centros agregados, ${rep.json.total_encuestas_json} encuesta(s) JSON, cadena SHA-256 íntegra = true.`;
});

console.log(`\nRESUMEN: ${results.filter(r => r.status === 'APROBADO').length}/${results.length} pruebas aprobadas.`);
