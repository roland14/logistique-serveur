import { useEffect, useRef } from 'react';

/**
 * Douchette USB (ou Bluetooth) : elle « tape » le code très vite puis appuie sur Entrée.
 * Quand aucun champ de saisie n'a le curseur, on reconnaît cette frappe rapide et on appelle surScan(code).
 * Dans un champ, la douchette tape normalement dans le champ (les écrans de saisie gèrent eux-mêmes le code).
 */
const ECART_MAX_MS = 50; // une personne tape rarement plus vite que 50 ms entre deux touches
const LONGUEUR_MIN = 3;

export function useDouchette(surScan: (code: string) => void, actif = true) {
  const rappel = useRef(surScan);
  rappel.current = surScan;

  useEffect(() => {
    if (!actif) return;
    let tampon = '';
    let derniere = 0;

    const touche = (e: KeyboardEvent) => {
      const cible = e.target as HTMLElement | null;
      if (cible && (cible.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(cible.tagName))) return;
      if (e.ctrlKey || e.altKey || e.metaKey) return;

      const maintenant = performance.now();
      if (maintenant - derniere > ECART_MAX_MS) tampon = '';
      derniere = maintenant;

      if (e.key === 'Enter') {
        if (tampon.length >= LONGUEUR_MIN) {
          e.preventDefault();
          rappel.current(tampon);
        }
        tampon = '';
        return;
      }
      if (e.key.length === 1) tampon += e.key;
    };

    window.addEventListener('keydown', touche);
    return () => window.removeEventListener('keydown', touche);
  }, [actif]);
}
