const BASE = 'http://127.0.0.1:8080';
const CONCURRENCY = 50;

async function runLoadTest() {
  console.log(`=== PRUEBA DE CARGA Y CONCURRENCIA (${CONCURRENCY} USUARIOS SIMULTÁNEOS) ===`);
  console.log(`Fecha: ${new Date().toISOString()} | Endpoint: GET /api/oirs/consulta?q=PLC-OIRS-2026-000102\n`);

  const startAll = performance.now();
  const tasks = Array.from({ length: CONCURRENCY }, async (_, idx) => {
    const t0 = performance.now();
    const res = await fetch(`${BASE}/api/oirs/consulta?q=PLC-OIRS-2026-000102`);
    await res.text();
    return { idx, status: res.status, ms: performance.now() - t0 };
  });

  const outcomes = await Promise.all(tasks);
  const totalMs = performance.now() - startAll;
  const latencies = outcomes.map(o => o.ms).sort((a, b) => a - b);
  const okCount = outcomes.filter(o => o.status === 200).length;
  const avg = latencies.reduce((a, b) => a + b, 0) / latencies.length;
  const p95 = latencies[Math.floor(latencies.length * 0.95)];

  console.log(`Solicitudes totales:   ${CONCURRENCY}`);
  console.log(`Respuestas HTTP 200:   ${okCount}/${CONCURRENCY} (${((okCount / CONCURRENCY) * 100).toFixed(1)}%)`);
  console.log(`Tiempo total lote:     ${totalMs.toFixed(1)} ms`);
  console.log(`Latencia mínima:       ${latencies[0].toFixed(1)} ms`);
  console.log(`Latencia promedio:     ${avg.toFixed(1)} ms`);
  console.log(`Latencia P95:          ${p95.toFixed(1)} ms`);
  console.log(`Latencia máxima:       ${latencies[latencies.length - 1].toFixed(1)} ms`);
  console.log(`Umbral aceptación:     < 2000.0 ms -> ${p95 < 2000 ? 'APROBADO' : 'EXCEDIDO'}`);
}

runLoadTest();
