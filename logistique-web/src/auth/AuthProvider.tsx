import { useQueryClient } from '@tanstack/react-query';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { api, ecouter } from '@/api/client';
import * as session from '@/api/session';
import type { Moi, Paire } from '@/api/types';

type Etat = 'chargement' | 'deconnecte' | 'connecte';

interface Auth {
  etat: Etat;
  moi: Moi | null;
  connecter: (identifiant: string, motDePasse: string) => Promise<void>;
  deconnecter: () => Promise<void>;
  deconnecterPartout: () => Promise<void>;
  changerMotDePasse: (ancien: string, nouveau: string) => Promise<void>;
  recharger: () => Promise<void>;
  /** Raison de la dernière déconnexion forcée, pour l'afficher sur l'écran de connexion. */
  raison: string | null;
}

const Contexte = createContext<Auth | null>(null);

const INACTIVITE_MINUTES = Number(import.meta.env.VITE_INACTIVITE_MINUTES ?? 60);

export function AuthProvider({ children }: { children: ReactNode }) {
  const client = useQueryClient();
  const [etat, setEtat] = useState<Etat>('chargement');
  const [moi, setMoi] = useState<Moi | null>(null);
  const [raison, setRaison] = useState<string | null>(null);

  const oublier = useCallback(
    (pourquoi: string | null) => {
      session.effacer();
      setMoi(null);
      setEtat('deconnecte');
      setRaison(pourquoi);
      client.clear();
    },
    [client],
  );

  const recharger = useCallback(async () => {
    const m = await api.get<Moi>('/v1/moi');
    setMoi(m);
    setEtat('connecte');
  }, []);

  // Au démarrage : reprendre la session enregistrée s'il y en a une.
  useEffect(() => {
    if (!session.lire()) {
      setEtat('deconnecte');
      return;
    }
    recharger().catch(() => oublier(null));
  }, [recharger, oublier]);

  // Session perdue (expirée, fermée depuis un autre appareil) ou déconnexion dans un autre onglet.
  useEffect(() => {
    const a = ecouter('session-perdue', () => oublier('Votre session a expiré. Veuillez vous reconnecter.'));
    const b = session.surChangementAilleurs((s) => {
      if (!s) oublier(null);
    });
    return () => {
      a();
      b();
    };
  }, [oublier]);

  // Mot de passe provisoire : le serveur refuse tout le reste tant qu'il n'est pas changé.
  useEffect(
    () =>
      ecouter('mot-de-passe-a-changer', () => {
        setMoi((m) => (m ? { ...m, utilisateur: { ...m.utilisateur, doit_changer_mdp: true } } : m));
      }),
    [],
  );

  const connecter = useCallback(
    async (identifiant: string, motDePasse: string) => {
      const p = await api.post<Paire>('/v1/auth/connexion', { identifiant, mot_de_passe: motDePasse }, { connecte: false });
      client.clear();
      session.enregistrer(p);
      setRaison(null);
      await recharger();
    },
    [client, recharger],
  );

  const deconnecter = useCallback(async () => {
    const s = session.lire();
    if (s) {
      await api.post('/v1/auth/deconnexion', { jeton_renouvellement: s.renouvellement }, { connecte: false }).catch(() => undefined);
    }
    oublier(null);
  }, [oublier]);

  const deconnecterPartout = useCallback(async () => {
    await api.post('/v1/auth/deconnexion-partout');
    oublier('Vous avez été déconnecté de tous vos appareils.');
  }, [oublier]);

  const changerMotDePasse = useCallback(
    async (ancien: string, nouveau: string) => {
      const p = await api.post<Paire>('/v1/auth/mot-de-passe', { ancien_mot_de_passe: ancien, nouveau_mot_de_passe: nouveau });
      session.enregistrer(p);
      await recharger();
    },
    [recharger],
  );

  // Déconnexion automatique après une période sans activité (PC partagé au magasin).
  const derniereActivite = useRef(Date.now());
  useEffect(() => {
    if (etat !== 'connecte' || !(INACTIVITE_MINUTES > 0)) return;
    const noter = () => {
      derniereActivite.current = Date.now();
    };
    const evenements = ['pointerdown', 'keydown', 'scroll', 'touchstart'] as const;
    evenements.forEach((e) => window.addEventListener(e, noter, { passive: true }));
    const minuterie = window.setInterval(() => {
      if (Date.now() - derniereActivite.current > INACTIVITE_MINUTES * 60_000) {
        void deconnecter().then(() =>
          setRaison(`Déconnexion automatique après ${INACTIVITE_MINUTES} minutes sans activité.`),
        );
      }
    }, 30_000);
    return () => {
      evenements.forEach((e) => window.removeEventListener(e, noter));
      window.clearInterval(minuterie);
    };
  }, [etat, deconnecter]);

  const valeur = useMemo<Auth>(
    () => ({ etat, moi, connecter, deconnecter, deconnecterPartout, changerMotDePasse, recharger, raison }),
    [etat, moi, connecter, deconnecter, deconnecterPartout, changerMotDePasse, recharger, raison],
  );

  return <Contexte.Provider value={valeur}>{children}</Contexte.Provider>;
}

export function useAuth(): Auth {
  const c = useContext(Contexte);
  if (!c) throw new Error('useAuth hors de AuthProvider');
  return c;
}

/** Pour les écrans protégés : moi n'est jamais nul. */
export function useMoi(): Moi {
  const { moi } = useAuth();
  if (!moi) throw new Error('useMoi sans utilisateur connecté');
  return moi;
}
