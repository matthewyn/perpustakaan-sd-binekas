export const HOSTED_QA_ORIGIN = 'https://perpus-qa.sekolahbinekas.sch.id';

export function validateQaApplicationUrl(value, env = process.env) {
  if (env.QA_ENVIRONMENT !== 'qa') throw new Error('QA application tests require QA_ENVIRONMENT=qa.');
  let url;
  try { url = new URL(value); } catch { throw new Error('Set a valid QA application URL.'); }
  if (url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
    throw new Error('QA application URLs must be root origins without credentials, query strings or fragments.');
  }
  const local = url.protocol === 'http:' && ['127.0.0.1', 'localhost'].includes(url.hostname) &&
    Number(url.port || 80) >= 1024;
  if (!local && url.origin !== HOSTED_QA_ORIGIN) {
    throw new Error(`QA tests allow local applications or exactly ${HOSTED_QA_ORIGIN}.`);
  }
  return url.origin;
}

export function allowQaBrowserRequest(request, qaOrigin) {
  const url = new URL(request.url);
  if (url.origin === qaOrigin) return true;
  // Third-party static assets can load; navigation and API/form traffic stay in QA.
  return !request.navigation && ['GET', 'HEAD'].includes(request.method) && url.protocol === 'https:' &&
    ['image', 'font', 'stylesheet', 'script', 'media'].includes(request.resourceType);
}
