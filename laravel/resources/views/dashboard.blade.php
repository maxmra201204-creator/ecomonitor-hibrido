<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EcoMonitor Platform · CivicFlow Tech</title>
<style>
  :root { --fondo:#f4f6f5; --tarjeta:#fff; --tinta:#17211c; --suave:#5d6b64; --borde:#dde3df;
          --ok:#1f8a4c; --aviso:#c27c0e; --mal:#c2362b; --gris:#8a958f; --acento:#1d6f8f; }
  * { box-sizing: border-box; }
  body { margin:0; font:14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background:var(--fondo); color:var(--tinta); }
  header { display:flex; align-items:center; justify-content:space-between; padding:16px 28px; background:#123b2c; color:#e9f3ee; }
  header h1 { margin:0; font-size:20px; font-weight:650; letter-spacing:.2px; }
  header small { color:#a9c7b8; font-size:12.5px; }
  .vivo { display:flex; align-items:center; gap:8px; font-size:13px; }
  .punto { width:9px; height:9px; border-radius:50%; background:#5fd38d; box-shadow:0 0 0 3px rgba(95,211,141,.25); }
  .punto.caido { background:#e26a5f; box-shadow:0 0 0 3px rgba(226,106,95,.25); }
  main { padding:20px 28px 36px; max-width:1320px; margin:0 auto; }
  h2 { font-size:13px; text-transform:uppercase; letter-spacing:.6px; color:var(--suave); margin:22px 0 10px; font-weight:600; }
  .rejilla { display:grid; gap:12px; }
  h2 .unidad { text-transform:none; letter-spacing:0; }
  .grafica svg { display:block; width:100%; height:auto; }
  .disp { grid-template-columns:repeat(auto-fill, minmax(290px, 1fr)); }
  .vars { grid-template-columns:repeat(auto-fill, minmax(190px, 1fr)); }
  .tarjeta { background:var(--tarjeta); border:1px solid var(--borde); border-radius:10px; padding:14px 16px; }
  .disp .tarjeta { border-left:4px solid var(--gris); }
  .disp .en_linea { border-left-color:var(--ok); }
  .disp .configurando, .disp .iniciando { border-left-color:var(--acento); }
  .disp .sin_respuesta, .disp .error_config { border-left-color:var(--aviso); }
  .disp .error, .disp .desconectado, .disp .recolector_detenido { border-left-color:var(--mal); }
  .fila { display:flex; justify-content:space-between; align-items:baseline; gap:8px; }
  .nombre { font-weight:600; white-space:nowrap; }
  .chip { font-size:11.5px; padding:2px 8px; border-radius:999px; background:#eef2f0; color:var(--suave); white-space:nowrap; }
  .estado { font-size:12px; font-weight:600; }
  .estado.en_linea { color:var(--ok); } .estado.sin_respuesta, .estado.error_config { color:var(--aviso); }
  .estado.error, .estado.desconectado, .estado.recolector_detenido { color:var(--mal); } .estado.configurando { color:var(--acento); }
  .detalle { color:var(--suave); font-size:12.5px; margin-top:4px; min-height:18px; }
  .metricas { display:flex; gap:14px; margin-top:8px; font-size:12px; color:var(--suave); }
  .metricas b { color:var(--tinta); font-weight:600; }
  .valor { font-size:28px; font-weight:650; margin-top:4px; font-variant-numeric:tabular-nums; }
  .valor small { font-size:13px; color:var(--suave); font-weight:500; margin-left:3px; }
  .valor.aviso { color:var(--aviso); } .valor.critico { color:var(--mal); }
  .fuente { font-size:12px; color:var(--suave); display:flex; justify-content:space-between; }
  .vars .tarjeta { cursor:pointer; }
  .vars .tarjeta.activa { outline:2px solid var(--acento); outline-offset:-1px; }
  .sin-dato { color:var(--gris); font-size:13px; margin-top:12px; }
  .grafica { padding:16px 18px 8px; }
  .leyenda { display:flex; gap:16px; font-size:12.5px; color:var(--suave); flex-wrap:wrap; }
  .leyenda span::before { content:""; display:inline-block; width:18px; height:0; border-top:2.5px solid var(--c); margin-right:6px; vertical-align:middle; }
  .leyenda span.externa::before { border-top-style:dashed; }
  svg text { font-size:11.5px; fill:var(--suave); }
  table { width:100%; border-collapse:collapse; font-size:13px; }
  th, td { text-align:left; padding:8px 10px; border-bottom:1px solid var(--borde); }
  th { color:var(--suave); font-weight:600; font-size:12px; }
  .nivel { font-weight:650; text-transform:uppercase; font-size:11.5px; }
  .nivel.aviso { color:var(--aviso); } .nivel.critico { color:var(--mal); }
  .error-red { background:#fdecea; color:var(--mal); border:1px solid #f3c4bf; padding:10px 14px; border-radius:8px; margin-top:14px; }
</style>
</head>
<body>
<div id="app">
@verbatim
  <header>
    <div>
      <h1>EcoMonitor Platform</h1>
      <small>CivicFlow Tech · monitoreo ambiental en tiempo real · estaciones seriales + APIs de terceros</small>
    </div>
    <div class="vivo">
      <span class="punto" :class="{ caido: errorRed }"></span>
      <span v-if="!errorRed">En vivo · {{ horaActualizacion }} · {{ estado ? estado.lecturas_ultimo_minuto : 0 }} lecturas/min</span>
      <span v-else>Sin conexión con el servidor</span>
    </div>
  </header>

  <main>
    <div v-if="errorRed" class="error-red">No se pudo consultar /api/estado: {{ errorRed }}. Se reintenta cada 2 s.</div>

    <h2>Dispositivos ({{ dispositivos.length }})</h2>
    <div class="rejilla disp">
      <div v-for="d in dispositivos" :key="d.id" class="tarjeta" :class="d.estado">
        <div class="fila">
          <span class="nombre">{{ d.id }}</span>
          <span class="chip">{{ d.tipo === 'serial' ? 'Puerto serial · ' + d.formato : 'API de terceros' }}</span>
        </div>
        <div class="fila" style="margin-top:2px">
          <span style="color:var(--suave);font-size:12.5px">{{ d.descripcion }}</span>
        </div>
        <div class="estado" :class="d.estado" style="margin-top:6px">{{ textoEstado(d.estado) }}</div>
        <div class="detalle">{{ d.detalle }}</div>
        <div class="metricas">
          <span>última: <b>{{ d.hace_s === null ? '—' : d.hace_s.toFixed(1) + ' s' }}</b></span>
          <span>tramas: <b>{{ d.tramas_ok }}</b></span>
          <span>errores: <b>{{ d.errores }}</b></span>
          <span v-if="d.tipo === 'serial'">ping: <b>{{ d.rtt_ms === null ? '—' : d.rtt_ms + ' ms' }}</b></span>
          <span v-else>latencia: <b>{{ d.latencia_ms === null ? '—' : Math.round(d.latencia_ms) + ' ms' }}</b></span>
        </div>
      </div>
    </div>

    <h2>Variables (clic para graficar)</h2>
    <div class="rejilla vars">
      <div v-for="v in variables" :key="v.clave" class="tarjeta" :class="{ activa: v.clave === seleccion }" @click="elegir(v.clave)">
        <div class="fila"><span class="nombre">{{ v.nombre }}</span><span class="chip">{{ v.unidad }}</span></div>
        <template v-if="v.fuentes.length">
          <div class="valor" :class="nivel(v.clave, principal(v).valor)">
            {{ formato(principal(v).valor) }}<small>{{ v.unidad }}</small>
          </div>
          <div v-for="f in v.fuentes" :key="f.dispositivo" class="fuente">
            <span>{{ f.dispositivo }}</span><span>{{ formato(f.valor) }} · {{ f.hace_s.toFixed(0) }} s</span>
          </div>
        </template>
        <div v-else class="sin-dato">sin lecturas</div>
      </div>
    </div>

    <h2>{{ serie ? serie.nombre : 'Gráfica' }} <span class="unidad">{{ serie ? '(' + serie.unidad + ')' : '' }}</span> · últimos 5 minutos</h2>
    <div class="tarjeta grafica">
      <div class="leyenda">
        <span v-for="(s, i) in lineas" :key="s.id" :class="s.externa ? 'externa' : ''" :style="{ '--c': s.color }">{{ s.id }}</span>
        <span v-if="umbralActual && serie" :style="{ '--c': '#c27c0e' }" class="externa">aviso {{ umbralActual.aviso }} {{ serie.unidad }}</span>
      </div>
      <svg viewBox="0 0 1000 280" width="100%" role="img" :aria-label="serie ? 'Gráfica de ' + serie.nombre : 'Gráfica'">
        <g v-for="t in ejeY" :key="'y' + t.v">
          <line :x1="G.izq" :x2="G.w - G.der" :y1="t.y" :y2="t.y" stroke="#e7ece9"/>
          <text :x="G.izq - 8" :y="t.y + 4" text-anchor="end">{{ t.texto }}</text>
        </g>
        <g v-for="t in ejeX" :key="'x' + t.x">
          <text :x="t.x" :y="G.h - 6" text-anchor="middle">{{ t.texto }}</text>
        </g>
        <line v-if="umbralActual && yUmbral !== null" :x1="G.izq" :x2="G.w - G.der" :y1="yUmbral" :y2="yUmbral"
              stroke="#c27c0e" stroke-width="1.25" stroke-dasharray="5 4"/>
        <polyline v-for="s in lineas" :key="'l' + s.id" :points="s.puntos" fill="none" :stroke="s.color"
                  stroke-width="2" :stroke-dasharray="s.externa ? '6 4' : null" stroke-linejoin="round"/>
        <text v-if="!lineas.length" :x="G.w / 2" :y="G.h / 2" text-anchor="middle">sin datos en los últimos 5 minutos</text>
      </svg>
    </div>

    <h2>Alertas activas ({{ alertas.length }})</h2>
    <div class="tarjeta" style="padding:4px 6px">
      <table v-if="alertas.length">
        <thead><tr><th>Nivel</th><th>Dispositivo</th><th>Variable</th><th>Promedio al abrir</th><th>Máximo</th><th>Umbral</th><th>Desde</th></tr></thead>
        <tbody>
          <tr v-for="a in alertas" :key="a.id">
            <td><span class="nivel" :class="a.nivel">{{ a.nivel }}</span></td>
            <td>{{ a.dispositivo }}</td><td>{{ nombreVar(a.variable) }}</td>
            <td>{{ formato(a.valor) }} {{ a.unidad }}</td><td>{{ formato(a.maximo) }} {{ a.unidad }}</td>
            <td>{{ a.umbral }} {{ a.unidad }}</td><td>{{ hora(a.inicio) }}</td>
          </tr>
        </tbody>
      </table>
      <div v-else class="sin-dato" style="padding:6px 8px 10px">Sin alertas activas.</div>
    </div>
  </main>
@endverbatim
</div>

<script src="https://cdn.jsdelivr.net/npm/vue@3.5/dist/vue.global.prod.js"></script>
<script>
const UMBRALES = @json($umbrales);
const COLORES = ['#1d6f8f', '#c2362b', '#1f8a4c', '#7a4fb5'];
const { createApp } = Vue;

createApp({
  data() {
    return { estado: null, serie: null, seleccion: 'pm25', errorRed: null, horaActualizacion: '—',
             G: { w: 1000, h: 280, izq: 52, der: 16, arr: 12, aba: 26 } };
  },
  computed: {
    dispositivos() { return this.estado ? this.estado.dispositivos : []; },
    variables() { return this.estado ? this.estado.variables : []; },
    alertas() { return this.estado ? this.estado.alertas_activas : []; },
    umbralActual() { return UMBRALES[this.seleccion] || null; },
    // escala de la grafica: tiempo en X (ultimos 5 min), valores en Y con margen
    escala() {
      const s = this.serie;
      if (!s) return null;
      const valores = Object.values(s.series).flat().map(p => p[1]);
      if (this.umbralActual) valores.push(this.umbralActual.aviso);
      if (!valores.length) return null;
      let min = Math.min(...valores), max = Math.max(...valores);
      if (max - min < 1) { min -= 1; max += 1; }
      const pad = (max - min) * 0.12;
      return { t0: s.desde, t1: s.hasta, min: Math.max(0, min - pad), max: max + pad };
    },
    lineas() {
      const e = this.escala, G = this.G;
      if (!e) return [];
      const X = t => G.izq + (t - e.t0) / (e.t1 - e.t0) * (G.w - G.izq - G.der);
      const Y = v => G.arr + (1 - (v - e.min) / (e.max - e.min)) * (G.h - G.arr - G.aba);
      return Object.entries(this.serie.series).sort().map(([id, pts], i) => ({
        id, color: COLORES[i % COLORES.length], externa: id.startsWith('api-'),
        puntos: pts.map(p => X(p[0]).toFixed(1) + ',' + Y(p[1]).toFixed(1)).join(' '),
      }));
    },
    yUmbral() {
      const e = this.escala, G = this.G;
      if (!e || !this.umbralActual) return null;
      return G.arr + (1 - (this.umbralActual.aviso - e.min) / (e.max - e.min)) * (G.h - G.arr - G.aba);
    },
    ejeY() {
      const e = this.escala, G = this.G;
      if (!e) return [];
      const paso = this.pasoBonito((e.max - e.min) / 6), marcas = [];
      for (let v = Math.ceil(e.min / paso) * paso; v <= e.max; v += paso) {
        marcas.push({ v, y: G.arr + (1 - (v - e.min) / (e.max - e.min)) * (G.h - G.arr - G.aba),
                      texto: paso < 1 ? v.toFixed(1) : Math.round(v) });
      }
      return marcas;
    },
    ejeX() {
      const e = this.escala, G = this.G;
      if (!e) return [];
      const marcas = [];
      for (let k = 0; k <= 5; k++) {
        const t = e.t0 + k * (e.t1 - e.t0) / 5;
        marcas.push({ x: G.izq + k * (G.w - G.izq - G.der) / 5, texto: this.hora(t) });
      }
      return marcas;
    },
  },
  methods: {
    async cargarEstado() {
      try {
        const r = await fetch('/api/estado', { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error('HTTP ' + r.status);
        this.estado = await r.json();
        this.errorRed = null;
        this.horaActualizacion = this.hora(this.estado.generado);
      } catch (e) { this.errorRed = e.message; }
    },
    async cargarSerie() {
      try {
        const r = await fetch('/api/serie/' + this.seleccion + '?segundos=300');
        if (r.ok) this.serie = await r.json();
      } catch (e) { /* el error ya se muestra con /api/estado */ }
    },
    elegir(clave) { this.seleccion = clave; this.serie = null; this.cargarSerie(); },
    principal(v) { return v.fuentes.find(f => !f.dispositivo.startsWith('api-')) || v.fuentes[0]; },
    nivel(clave, valor) {
      const u = UMBRALES[clave];
      if (!u) return '';
      return valor >= u.critico ? 'critico' : valor >= u.aviso ? 'aviso' : '';
    },
    nombreVar(c) { const v = this.variables.find(x => x.clave === c); return v ? v.nombre : c; },
    formato(n) { return Math.abs(n) >= 100 ? Math.round(n).toString() : n.toFixed(1); },
    hora(t) { return new Date(t * 1000).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' }); },
    textoEstado(e) {
      return { en_linea: 'En línea', configurando: 'Configurando', iniciando: 'Iniciando', sin_respuesta: 'Sin respuesta',
               error_config: 'Formato de puerto rechazado', error: 'Error', desconectado: 'Desconectado',
               recolector_detenido: 'Recolector detenido' }[e] || e;
    },
    pasoBonito(x) {
      const p = Math.pow(10, Math.floor(Math.log10(x))), f = x / p;
      return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p;
    },
  },
  mounted() {
    this.cargarEstado();
    this.cargarSerie();
    setInterval(this.cargarEstado, 2000);      // tiempo real: el estado cada 2 s
    setInterval(this.cargarSerie, 4000);       // la grafica cada 4 s
  },
}).mount('#app');
</script>
</body>
</html>
