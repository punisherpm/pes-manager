// Cloudflare Worker — SoFIFA proxy for PM5 Converter
// Deploy: Cloudflare Dashboard → Workers & Pages → Create Worker → paste this → Deploy
// Usage: https://YOUR-WORKER.workers.dev/?url=https://sofifa.com/player/158023

export default {
  async fetch(request) {
    const corsHeaders = {
      'Access-Control-Allow-Origin': '*',
      'Access-Control-Allow-Methods': 'GET, OPTIONS',
      'Access-Control-Allow-Headers': 'Content-Type',
    };

    if (request.method === 'OPTIONS') {
      return new Response(null, { headers: corsHeaders });
    }

    const { searchParams } = new URL(request.url);
    const targetUrl = searchParams.get('url');

    if (!targetUrl || !/^https?:\/\/sofifa\.com\/player\/\d+/i.test(targetUrl)) {
      return new Response(JSON.stringify({ error: 'Bad URL' }), {
        status: 400,
        headers: { ...corsHeaders, 'Content-Type': 'application/json' },
      });
    }

    // Принудительно en-US: Sofifa геолокацирует CF-edge ноды и иначе может
    // вернуть страницу на нидерландском/итальянском/etc, ломая парсер статов.
    let enforcedUrl;
    try {
      const u = new URL(targetUrl);
      u.searchParams.set('hl', 'en-US');
      enforcedUrl = u.toString();
    } catch (e) {
      enforcedUrl = targetUrl + (targetUrl.indexOf('?') === -1 ? '?' : '&') + 'hl=en-US';
    }

    try {
      const resp = await fetch(enforcedUrl, {
        headers: {
          'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
          'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
          'Accept-Language': 'en-US,en;q=0.9',
          'Referer': 'https://sofifa.com/',
        },
      });

      const html = await resp.text();

      if (!resp.ok) {
        return new Response(JSON.stringify({ error: 'Upstream error', status: resp.status }), {
          status: 502,
          headers: { ...corsHeaders, 'Content-Type': 'application/json' },
        });
      }

      return new Response(JSON.stringify({ contents: html }), {
        headers: { ...corsHeaders, 'Content-Type': 'application/json; charset=utf-8' },
      });

    } catch (e) {
      return new Response(JSON.stringify({ error: e.message }), {
        status: 500,
        headers: { ...corsHeaders, 'Content-Type': 'application/json' },
      });
    }
  },
};
