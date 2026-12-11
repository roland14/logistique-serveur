import { createContext, useContext, useEffect, useRef, type MutableRefObject, type ReactNode } from 'react';

/**
 * Qui reçoit un code scanné (douchette hors champ de saisie, ou appareil photo) ?
 *  - par défaut : la recherche universelle (ouvre la fiche) ;
 *  - un écran de saisie (bon, transfert, inventaire) peut le prendre pour lui avec useScanPourCetEcran().
 */
type Gestionnaire = (code: string) => void;

const Contexte = createContext<MutableRefObject<Gestionnaire | null> | null>(null);

export function ScanFournisseur({ children }: { children: ReactNode }) {
  const ref = useRef<Gestionnaire | null>(null);
  return <Contexte.Provider value={ref}>{children}</Contexte.Provider>;
}

/** Pour la coquille : le gestionnaire de l'écran courant, s'il y en a un. */
export function useGestionnaireEcran(): MutableRefObject<Gestionnaire | null> {
  const ref = useContext(Contexte);
  if (!ref) throw new Error('ScanFournisseur manquant');
  return ref;
}

/** Pour un écran de saisie : tant qu'il est affiché, les codes scannés lui arrivent. */
export function useScanPourCetEcran(gestionnaire: Gestionnaire) {
  const ref = useContext(Contexte);
  const courant = useRef(gestionnaire);
  courant.current = gestionnaire;

  useEffect(() => {
    if (!ref) return;
    const g: Gestionnaire = (code) => courant.current(code);
    ref.current = g;
    return () => {
      if (ref.current === g) ref.current = null;
    };
  }, [ref]);
}
