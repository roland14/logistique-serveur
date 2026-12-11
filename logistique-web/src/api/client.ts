import * as session from './session';
import type { Paire } from './types';

/**
 * Appels à l'API Laravel. Les adresses sont relatives (/v1/...) : en développement Vite les renvoie vers
 * php artisan serve, en production Nginx les renvoie vers PHP. Le jeton d'accès est ajouté tout seul et
 * renouvelé quand il expire ; si la session est perdue, l'application revient à l'écran de connexion.
 */

/** Erreur renvoyée par l'API : {"erreur": {"code", "message", "details", "requete_id"}}. */
export class ErreurApi extends Error {
  constructor(
    public readonly statut: number,
    public readonly code: string,
    message: string,
    public readonly details: unknown = null,
    public readonly requeteId: string | null = null,
  ) {
    super(message);
    this.name = 'ErreurApi';
  }

  /** Erreurs de saisie (422) : champ -> message, pour les afficher sous chaque champ. */
  get champs(): Record<string, string> {
    if (!Array.isArray(this.details)) return {};
    const r: Record<string, string> = {};
    for (const d of this.details as Array<{ champ?: string; message?: string }>) {
      if (d.champ && d.message) r[d.champ] = d.message;
    }
    return r;
  }
}

type Evenement = 'session-perdue' | 'mot-de-passe-a-changer';
const ecouteurs = new Map<Evenement, Set<() => void>>();

export function ecouter(e: Evenement, fn: () => void): () => void {
  if (!ecouteurs.has(e)) ecouteurs.set(e, new Set());
  ecouteurs.get(e)!.add(fn);
  return () => ecouteurs.get(e)!.delete(fn);
}

function emettre(e: Evenement) {
  ecouteurs.get(e)?.forEach((fn) => fn());
}

async function lireErreur(r: Response): Promise<ErreurApi> {
  try {
    const corps = await r.json();
    const e = corps?.erreur;
    if (e?.code) return new ErreurApi(r.status, e.code, e.message ?? 'Erreur', e.details ?? null, e.requete_id ?? null);
  } catch {
    // réponse qui n'est pas du JSON (serveur arrêté, page d'erreur du proxy…)
  }
  if (r.status === 502 || r.status === 503 || r.status === 504) {
    return new ErreurApi(r.status, 'SERVEUR_INJOIGNABLE', 'Le serveur ne répond pas. Vérifiez qu\'il est démarré, puis réessayez.');
  }
  return new ErreurApi(r.status, 'ERREUR_HTTP', `Erreur ${r.status} du serveur.`);
}

/** Envoi brut, sans jeton. */
async function envoyer(methode: string, chemin: string, corps?: unknown, jeton?: string, signal?: AbortSignal): Promise<Response> {
  const entetes: Record<string, string> = { Accept: 'application/json' };
  if (corps !== undefined) entetes['Content-Type'] = 'application/json';
  if (jeton) entetes.Authorization = `Bearer ${jeton}`;
  try {
    return await fetch(chemin, { method: methode, headers: entetes, body: corps === undefined ? undefined : JSON.stringify(corps), signal });
  } catch (e) {
    if ((e as Error).name === 'AbortError') throw e;
    throw new ErreurApi(0, 'RESEAU', 'Pas de connexion au serveur. Vérifiez le réseau, puis réessayez.');
  }
}

/**
 * Renouvelle la paire de jetons. Un seul renouvellement à la fois, dans cet onglet et entre onglets.
 * Renvoie le jeton d'accès valable, ou null si la session est perdue.
 */
let enCours: Promise<string | null> | null = null;

export function renouveler(jetonUtilise?: string): Promise<string | null> {
  enCours ??= session
    .sousVerrou(async () => {
      const s = session.lire();
      if (!s) return null;
      // Un autre onglet a déjà renouvelé pendant qu'on attendait le verrou : on reprend ses jetons.
      if (s.acces !== jetonUtilise && s.expireA > Date.now()) return s.acces;
      const r = await envoyer('POST', '/v1/auth/renouveler', { jeton_renouvellement: s.renouvellement });
      if (!r.ok) {
        if (r.status === 401) {
          session.effacer();
          emettre('session-perdue');
        }
        return null;
      }
      return session.enregistrer((await r.json()) as Paire).acces;
    })
    .finally(() => {
      enCours = null;
    });
  return enCours;
}

async function jetonValable(): Promise<string | null> {
  const s = session.lire();
  if (!s) return null;
  if (s.expireA > Date.now()) return s.acces;
  return renouveler(s.acces);
}

export interface Options {
  params?: Record<string, string | number | boolean | string[] | null | undefined>;
  corps?: unknown;
  signal?: AbortSignal;
  /** false : n'envoie pas de jeton (connexion). */
  connecte?: boolean;
}

function adresse(chemin: string, params?: Options['params']): string {
  if (!params) return chemin;
  const q = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v === null || v === undefined || v === '') continue;
    if (Array.isArray(v)) {
      v.forEach((x) => q.append(`${k}[]`, x));
      continue;
    }
    q.set(k, typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
  }
  const texte = q.toString();
  return texte ? `${chemin}?${texte}` : chemin;
}

export async function appeler<T>(methode: string, chemin: string, options: Options = {}): Promise<T> {
  const url = adresse(chemin, options.params);
  let jeton = options.connecte === false ? undefined : (await jetonValable()) ?? undefined;
  let r = await envoyer(methode, url, options.corps, jeton, options.signal);

  // Jeton refusé (expiré entre-temps, renouvelé ailleurs) : un seul nouvel essai après renouvellement.
  if (r.status === 401 && jeton) {
    const nouveau = await renouveler(jeton);
    if (nouveau) {
      jeton = nouveau;
      r = await envoyer(methode, url, options.corps, jeton, options.signal);
    }
  }

  if (!r.ok) {
    const erreur = await lireErreur(r);
    if (erreur.code === 'MOT_DE_PASSE_A_CHANGER') emettre('mot-de-passe-a-changer');
    if (r.status === 401 && options.connecte !== false) {
      session.effacer();
      emettre('session-perdue');
    }
    throw erreur;
  }
  if (r.status === 204) return undefined as T;
  return (await r.json()) as T;
}

/** Document PDF (bon, étiquettes…) : récupéré avec le jeton, puis ouvert dans un nouvel onglet. */
export async function ouvrirDocument(chemin: string, params?: Options['params']): Promise<void> {
  // L'onglet est ouvert tout de suite (sinon le navigateur le bloque), puis rempli quand le PDF arrive.
  const onglet = window.open('', '_blank');
  try {
    const url = adresse(chemin, params);
    let jeton = (await jetonValable()) ?? undefined;
    let r = await envoyer('GET', url, undefined, jeton);
    if (r.status === 401 && jeton) {
      jeton = (await renouveler(jeton)) ?? undefined;
      if (jeton) r = await envoyer('GET', url, undefined, jeton);
    }
    if (!r.ok) throw await lireErreur(r);
    const lien = URL.createObjectURL(await r.blob());
    if (onglet) onglet.location.href = lien;
    else window.location.href = lien;
    window.setTimeout(() => URL.revokeObjectURL(lien), 120_000);
  } catch (e) {
    onglet?.close();
    throw e;
  }
}

export const api = {
  get: <T>(chemin: string, params?: Options['params'], signal?: AbortSignal) => appeler<T>('GET', chemin, { params, signal }),
  post: <T>(chemin: string, corps?: unknown, options: Omit<Options, 'corps'> = {}) => appeler<T>('POST', chemin, { ...options, corps }),
  patch: <T>(chemin: string, corps?: unknown) => appeler<T>('PATCH', chemin, { corps }),
  put: <T>(chemin: string, corps?: unknown) => appeler<T>('PUT', chemin, { corps }),
  delete: <T>(chemin: string) => appeler<T>('DELETE', chemin),
};

/** Message lisible pour n'importe quelle erreur. */
export function messageErreur(e: unknown): string {
  if (e instanceof ErreurApi) return e.message;
  if (e instanceof Error) return e.message;
  return 'Erreur inattendue.';
}
