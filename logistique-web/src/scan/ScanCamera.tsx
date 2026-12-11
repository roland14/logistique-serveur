import { Alert, Button, Group, Modal, Stack, Text, TextInput } from '@mantine/core';
import { IconAlertCircle, IconKeyboard } from '@tabler/icons-react';
import { useEffect, useRef, useState } from 'react';

/**
 * Lecture d'un code-barres (Code 128 de nos étiquettes, EAN des cartons, QR…) avec l'appareil photo
 * du téléphone ou de la tablette. La bibliothèque de lecture n'est chargée qu'à l'ouverture.
 * L'appareil photo n'est autorisé par le navigateur qu'en HTTPS (ou sur localhost).
 */
interface Props {
  ouvert: boolean;
  fermer: () => void;
  surCode: (code: string) => void;
  titre?: string;
}

export function ScanCamera({ ouvert, fermer, surCode, titre = 'Scanner un code' }: Props) {
  const video = useRef<HTMLVideoElement>(null);
  const [erreur, setErreur] = useState<string | null>(null);
  const [manuel, setManuel] = useState('');
  const rappel = useRef(surCode);
  rappel.current = surCode;

  useEffect(() => {
    if (!ouvert) return;
    let arret: (() => void) | null = null;
    let annule = false;
    setErreur(null);

    (async () => {
      if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
        setErreur("L'appareil photo n'est disponible qu'avec une adresse sécurisée (https). Saisissez le code à la main.");
        return;
      }
      try {
        const { BrowserMultiFormatReader } = await import('@zxing/browser');
        if (annule || !video.current) return;
        const lecteur = new BrowserMultiFormatReader();
        const controles = await lecteur.decodeFromConstraints(
          { video: { facingMode: { ideal: 'environment' } }, audio: false },
          video.current,
          (resultat) => {
            if (resultat) {
              controles.stop();
              if ('vibrate' in navigator) navigator.vibrate?.(80);
              rappel.current(resultat.getText());
            }
          },
        );
        if (annule) controles.stop();
        else arret = () => controles.stop();
      } catch (e) {
        const nom = (e as Error).name;
        setErreur(
          nom === 'NotAllowedError'
            ? "L'accès à l'appareil photo a été refusé. Autorisez-le dans les réglages du navigateur, ou saisissez le code."
            : nom === 'NotFoundError'
              ? 'Aucun appareil photo trouvé sur cet appareil.'
              : "Impossible d'ouvrir l'appareil photo.",
        );
      }
    })();

    return () => {
      annule = true;
      arret?.();
    };
  }, [ouvert]);

  const valider = () => {
    const code = manuel.trim();
    if (code.length >= 2) {
      setManuel('');
      surCode(code);
    }
  };

  return (
    <Modal opened={ouvert} onClose={fermer} title={titre} centered size="lg" radius="xl">
      <Stack>
        {erreur ? (
          <Alert color="orange" icon={<IconAlertCircle />} radius="lg">
            {erreur}
          </Alert>
        ) : (
          <div className="cadre-scan">
            <video ref={video} className="video-scan" muted playsInline />
          </div>
        )}
        <Text size="sm" c="dimmed">
          Placez le code-barres dans le cadre, bien éclairé. Ou tapez-le :
        </Text>
        <Group align="flex-end" wrap="nowrap">
          <TextInput
            flex={1}
            leftSection={<IconKeyboard size={18} />}
            placeholder="Référence, n° de série, n° de bon…"
            value={manuel}
            onChange={(e) => setManuel(e.currentTarget.value)}
            onKeyDown={(e) => e.key === 'Enter' && valider()}
          />
          <Button onClick={valider}>Valider</Button>
        </Group>
      </Stack>
    </Modal>
  );
}
