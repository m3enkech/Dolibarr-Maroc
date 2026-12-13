import { useEffect, useId, useState, type DragEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { useConfirmer } from '@/components/Confirmation';
import { erreurImage } from '@/components/ImageProduitChamp';
import { useT } from '@/lib/langue';
import type { Parametres } from '@/types';

/** Mêmes règles que le serveur, qui reste seul juge (il lit le contenu réel). */
const TYPES_ACCEPTES = ['image/jpeg', 'image/png', 'image/webp'];
const OCTETS_MAX = 2 * 1024 * 1024;

/**
 * La zone « Logo » de l'identité de l'entreprise : aperçu, choisir ou
 * remplacer (bouton ou glisser-déposer), retirer avec confirmation.
 *
 * Même motif qu'ImageProduitChamp : le fichier part tout de suite, sans
 * attendre le bouton « Enregistrer » du formulaire — c'est un fichier, pas un
 * champ. L'aperçu reprend la boîte de l'en-tête des PDF (50 × 20 mm, soit
 * 5 : 2) sur fond clair : ce que l'on voit est ce qui s'imprimera.
 *
 * Erreurs : le message s'affiche sous le champ, relié par aria-describedby
 * seulement tant qu'il est là, et il est annoncé par la région polie de
 * l'état (un seul point d'annonce, pas un role="alert" de plus).
 */
export default function LogoEntrepriseChamp({
    logoUrl,
    nom,
    modifiable,
}: {
    logoUrl: string | null;
    /** Raison sociale : texte alternatif de l'aperçu. */
    nom: string;
    modifiable: boolean;
}) {
    const t = useT();
    const confirmer = useConfirmer();
    const queryClient = useQueryClient();
    const { updateTenant } = useAuth();
    const idChamp = useId();
    const idAide = useId();
    const idErreur = useId();
    const [erreur, setErreur] = useState<string | null>(null);
    const [survol, setSurvol] = useState(false);
    // Lien qui n'a pas chargé (page ouverte au-delà de la vie du lien signé,
    // fichier absent du serveur) : retenu PAR ADRESSE, un nouveau logo repart
    // d'un état sain.
    const [apercuEnEchec, setApercuEnEchec] = useState<string | null>(null);

    // Un refus d'un envoi précédent ne survit pas à un logo changé ailleurs.
    useEffect(() => setErreur(null), [logoUrl]);

    const appliquer = (maj: Parametres) => {
        setErreur(null);
        // Seul le lien change : l'identité garde sa référence, sans quoi le
        // formulaire voisin se réinitialiserait et perdrait une saisie en cours.
        queryClient.setQueryData<Parametres>(['parametres'], (ancien) => (ancien ? { ...ancien, logo_url: maj.logo_url } : maj));
        // La barre latérale suit sans attendre le prochain chargement.
        updateTenant({ logo_url: maj.logo_url });
    };

    const envoi = useMutation({
        mutationFn: async (fichier: File) => {
            const donnees = new FormData();
            donnees.append('logo', fichier);
            return (await api.post<{ data: Parametres }>('/parametres/logo', donnees)).data.data;
        },
        onSuccess: appliquer,
        onError: (err) => setErreur(erreurImage(err, t("Le logo n'a pas pu être enregistré."), 'logo')),
    });

    const retrait = useMutation({
        mutationFn: async () => (await api.delete<{ data: Parametres }>('/parametres/logo')).data.data,
        onSuccess: appliquer,
        onError: (err) => setErreur(erreurImage(err, t("Le logo n'a pas pu être retiré."), 'logo')),
    });

    const occupe = envoi.isPending || retrait.isPending;

    const prendre = (fichier: File | undefined) => {
        if (!fichier || occupe || !modifiable) return;
        if (!TYPES_ACCEPTES.includes(fichier.type)) {
            setErreur(t('Seules les images JPEG, PNG ou WebP sont acceptées.'));
            return;
        }
        if (fichier.size > OCTETS_MAX) {
            setErreur(t('Le logo dépasse 2 Mo.'));
            return;
        }
        setErreur(null);
        envoi.mutate(fichier);
    };

    const retirer = async () => {
        const oui = await confirmer({
            titre: t('Retirer le logo ?'),
            message: t('Vos documents imprimés ne porteront plus de logo ; vous pourrez en choisir un autre.'),
            action: t('Retirer'),
            danger: true,
        });
        if (oui) retrait.mutate();
    };

    const deposer = (e: DragEvent) => {
        e.preventDefault();
        setSurvol(false);
        prendre(e.dataTransfer.files[0]);
    };

    const etat = envoi.isPending ? t('Envoi du logo…') : retrait.isPending ? t('Retrait du logo…') : (erreur ?? '');

    return (
        <fieldset className="mt-5 min-w-0 border-b border-slate-100 pb-5">
            <legend className="float-left mb-3 w-full text-xs font-medium text-slate-600">{t('Logo')}</legend>

            <div className="clear-both flex flex-wrap items-start gap-4">
                <div
                    onDragOver={(e) => {
                        if (!modifiable) return;
                        e.preventDefault();
                        setSurvol(true);
                    }}
                    onDragLeave={() => setSurvol(false)}
                    onDrop={deposer}
                    className={`flex aspect-[5/2] w-56 shrink-0 items-center justify-center overflow-hidden rounded-lg border-2 border-dashed p-2 ${
                        survol ? 'border-emerald-500 bg-emerald-50' : 'border-slate-200 bg-white'
                    }`}
                >
                    {logoUrl && logoUrl === apercuEnEchec ? (
                        // Jamais d'icône d'image cassée : un cadre neutre qui dit quoi faire.
                        <span className="px-3 text-center text-xs text-slate-500">
                            {t('Logo indisponible. Rechargez la page pour l’afficher.')}
                        </span>
                    ) : logoUrl ? (
                        <img
                            src={logoUrl}
                            alt={t('Logo de {nom}', { nom })}
                            width={208}
                            height={83}
                            decoding="async"
                            onError={() => setApercuEnEchec(logoUrl)}
                            className="size-full object-contain"
                        />
                    ) : (
                        <span className="px-3 text-center text-xs text-slate-400">{t('Aucun logo')}</span>
                    )}
                </div>

                <div className="min-w-0 flex-1 space-y-2">
                    {modifiable && (
                        <div className="flex flex-wrap gap-2">
                            <label
                                htmlFor={idChamp}
                                className={`cursor-pointer rounded-md border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-emerald-500 ${
                                    occupe ? 'pointer-events-none opacity-60' : ''
                                }`}
                            >
                                {logoUrl ? t('Remplacer le logo') : t('Choisir un logo')}
                                <input
                                    id={idChamp}
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    disabled={occupe}
                                    aria-invalid={erreur ? true : false}
                                    aria-describedby={[idAide, erreur ? idErreur : null].filter(Boolean).join(' ')}
                                    onChange={(e) => {
                                        prendre(e.target.files?.[0]);
                                        // Le même fichier choisi deux fois doit redéclencher.
                                        e.target.value = '';
                                    }}
                                    className="sr-only"
                                />
                            </label>
                            {logoUrl && (
                                <button
                                    type="button"
                                    onClick={retirer}
                                    disabled={occupe}
                                    className="rounded-md px-3 py-1.5 text-sm text-red-600 transition hover:bg-red-50 disabled:opacity-60"
                                >
                                    {t('Retirer le logo')}
                                </button>
                            )}
                        </div>
                    )}
                    <p id={idAide} className="text-xs text-slate-500">
                        {t('Conseil : un PNG à fond transparent, d’au moins 400 px de large. JPEG, PNG ou WebP, 2 Mo au plus.')}{' '}
                        {t('Il s’imprime en haut à gauche de vos devis, factures, bons et relances.')}
                    </p>
                    {erreur && (
                        <p id={idErreur} className="text-xs text-red-600">
                            {erreur}
                        </p>
                    )}
                    {/* Une seule région d'annonce : la progression, puis le refus éventuel. */}
                    <p aria-live="polite" className="sr-only">
                        {etat}
                    </p>
                </div>
            </div>
        </fieldset>
    );
}
