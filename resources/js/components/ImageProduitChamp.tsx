import { useEffect, useId, useState, type DragEvent } from 'react';
import { useMutation } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useConfirmer } from '@/components/Confirmation';
import { useT } from '@/lib/langue';
import type { Produit } from '@/types';

/** Mêmes règles que le serveur, qui reste seul juge (il lit le contenu réel). */
const TYPES_ACCEPTES = ['image/jpeg', 'image/png', 'image/webp'];
const OCTETS_MAX = 5 * 1024 * 1024;

/** Le message d'un refus du serveur : celui du champ envoyé (`image` par défaut, `logo` pour le logo), sinon le message général. */
export function erreurImage(err: unknown, repli: string, champ = 'image'): string {
    const reponse = (err as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } })?.response;
    return reponse?.data?.errors?.[champ]?.join(' ') ?? reponse?.data?.message ?? repli;
}

/**
 * La zone d'image de la fiche produit : aperçu, « Choisir une image »
 * (ou glisser-déposer), remplacer, retirer.
 *
 * - En MODIFICATION, l'image part tout de suite, indépendamment du bouton
 *   « Enregistrer » de la fiche : c'est un fichier, pas un champ du formulaire.
 * - En CRÉATION, le produit n'existe pas encore : le fichier est gardé en
 *   attente (aperçu local) et envoyé par la fiche juste après la création.
 *
 * Le contrôle côté navigateur (type, poids) évite un aller-retour inutile ;
 * le serveur refait tout, sur le CONTENU du fichier, et ses refus s'affichent
 * sous le champ.
 */
export default function ImageProduitChamp({
    produit,
    nom,
    fichierEnAttente,
    onFichierEnAttente,
    onProduitMisAJour,
    erreurExterne,
    modifiable = true,
}: {
    /** Le produit enregistré (modification) ; absent à la création. */
    produit?: Produit;
    /** Nom du produit : texte alternatif de l'aperçu. */
    nom: string;
    fichierEnAttente?: File | null;
    onFichierEnAttente?: (fichier: File | null) => void;
    onProduitMisAJour?: (produit: Produit) => void;
    /** Refus survenu ailleurs (envoi qui suit la création). */
    erreurExterne?: string | null;
    modifiable?: boolean;
}) {
    const t = useT();
    const confirmer = useConfirmer();
    const idChamp = useId();
    const idAide = useId();
    const idErreur = useId();
    const [erreur, setErreur] = useState<string | null>(erreurExterne ?? null);
    const [survol, setSurvol] = useState(false);
    const [apercuLocal, setApercuLocal] = useState<string | null>(null);
    // L'image enregistrée, tenue ICI et non relue dans la fiche : relire la
    // fiche réinitialiserait le formulaire qui l'entoure.
    const [imageEnregistree, setImageEnregistree] = useState<string | null>(produit?.image_url ?? null);
    // Lien enregistré qui n'a pas chargé : fiche ouverte au-delà de la vie du
    // lien signé (6 à 12 h), ou fichier absent du serveur. Retenu PAR ADRESSE,
    // comme MiniatureProduit : une nouvelle image repart d'un état sain.
    const [apercuEnEchec, setApercuEnEchec] = useState<string | null>(null);

    useEffect(() => setImageEnregistree(produit?.image_url ?? null), [produit?.id, produit?.image_url]);

    useEffect(() => setErreur(erreurExterne ?? null), [erreurExterne]);

    // Aperçu du fichier en attente : une adresse locale, rendue à la fin.
    useEffect(() => {
        if (!fichierEnAttente) {
            setApercuLocal(null);
            return;
        }
        const url = URL.createObjectURL(fichierEnAttente);
        setApercuLocal(url);
        return () => URL.revokeObjectURL(url);
    }, [fichierEnAttente]);

    const envoi = useMutation({
        mutationFn: async (fichier: File) => {
            const donnees = new FormData();
            donnees.append('image', fichier);
            const { data } = await api.post<{ data: Produit }>(`/produits/${produit!.id}/image`, donnees);
            return data.data;
        },
        onSuccess: (maj) => {
            setErreur(null);
            setImageEnregistree(maj.image_url);
            onProduitMisAJour?.(maj);
        },
        onError: (err) => setErreur(erreurImage(err, t("L'image n'a pas pu être enregistrée."))),
    });

    const retrait = useMutation({
        mutationFn: async () => (await api.delete<{ data: Produit }>(`/produits/${produit!.id}/image`)).data.data,
        onSuccess: (maj) => {
            setErreur(null);
            setImageEnregistree(maj.image_url);
            onProduitMisAJour?.(maj);
        },
        onError: (err) => setErreur(erreurImage(err, t("L'image n'a pas pu être retirée."))),
    });

    const occupe = envoi.isPending || retrait.isPending;

    const prendre = (fichier: File | undefined) => {
        if (!fichier || occupe) return;
        if (!TYPES_ACCEPTES.includes(fichier.type)) {
            setErreur(t('Seules les images JPEG, PNG ou WebP sont acceptées.'));
            return;
        }
        if (fichier.size > OCTETS_MAX) {
            setErreur(t("L'image dépasse 5 Mo."));
            return;
        }
        setErreur(null);
        if (produit) {
            envoi.mutate(fichier);
        } else {
            onFichierEnAttente?.(fichier);
        }
    };

    const retirer = async () => {
        if (!produit) {
            onFichierEnAttente?.(null);
            return;
        }
        const oui = await confirmer({
            titre: t("Retirer l'image de « {nom} » ?", { nom }),
            message: t("L'image est supprimée ; vous pourrez en choisir une autre."),
            action: t('Retirer'),
            danger: true,
        });
        if (oui) retrait.mutate();
    };

    const deposer = (e: DragEvent) => {
        e.preventDefault();
        setSurvol(false);
        if (modifiable) prendre(e.dataTransfer.files[0]);
    };

    const apercu = apercuLocal ?? imageEnregistree;
    const aUneImage = apercu !== null;

    return (
        <fieldset className="min-w-0 rounded-xl bg-white p-5 shadow-sm">
            <legend className="sr-only">{t('Image')}</legend>
            <h2 className="mb-4 font-medium text-slate-900">{t('Image')}</h2>

            <div className="flex flex-wrap items-start gap-4">
                <div
                    onDragOver={(e) => {
                        if (!modifiable) return;
                        e.preventDefault();
                        setSurvol(true);
                    }}
                    onDragLeave={() => setSurvol(false)}
                    onDrop={deposer}
                    className={`flex size-40 shrink-0 items-center justify-center overflow-hidden rounded-lg border-2 border-dashed ${
                        survol ? 'border-emerald-500 bg-emerald-50' : 'border-slate-200 bg-slate-50'
                    }`}
                >
                    {aUneImage && apercu === apercuEnEchec ? (
                        // Jamais d'icône d'image cassée : un cadre neutre qui dit quoi faire.
                        <span className="px-3 text-center text-xs text-slate-500">
                            {/* Un fichier local que le navigateur ne sait pas afficher n'a
                                rien à recharger : le serveur tranchera à l'envoi. */}
                            {apercu === apercuLocal
                                ? t('Aperçu impossible pour ce fichier.')
                                : t('Image indisponible. Rechargez la fiche pour l’afficher.')}
                        </span>
                    ) : aUneImage ? (
                        <img
                            src={apercu}
                            alt={nom || t('Aperçu de l’image')}
                            width={160}
                            height={160}
                            decoding="async"
                            onError={() => setApercuEnEchec(apercu)}
                            className="size-full object-contain"
                        />
                    ) : (
                        <span className="px-3 text-center text-xs text-slate-400">{t('Aucune image')}</span>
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
                                {aUneImage ? t("Remplacer l'image") : t('Choisir une image')}
                                <input
                                    id={idChamp}
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    disabled={occupe}
                                    aria-invalid={erreur ? true : undefined}
                                    aria-describedby={[idAide, erreur ? idErreur : null].filter(Boolean).join(' ')}
                                    onChange={(e) => {
                                        prendre(e.target.files?.[0]);
                                        // Le même fichier choisi deux fois doit redéclencher.
                                        e.target.value = '';
                                    }}
                                    className="sr-only"
                                />
                            </label>
                            {aUneImage && (
                                <button
                                    type="button"
                                    onClick={retirer}
                                    disabled={occupe}
                                    className="rounded-md px-3 py-1.5 text-sm text-red-600 transition hover:bg-red-50 disabled:opacity-60"
                                >
                                    {t("Retirer l'image")}
                                </button>
                            )}
                        </div>
                    )}
                    <p id={idAide} className="text-xs text-slate-500">
                        {t('JPEG, PNG ou WebP, 5 Mo au plus. Vous pouvez aussi glisser une image sur le cadre.')}
                        {!produit && fichierEnAttente && <> {t("L'image sera envoyée à l'enregistrement du produit.")}</>}
                    </p>
                    <p aria-live="polite" className="text-xs text-slate-500">
                        {envoi.isPending ? t('Envoi de l’image…') : retrait.isPending ? t('Retrait de l’image…') : ''}
                    </p>
                    {erreur && (
                        <p id={idErreur} role="alert" className="text-xs text-red-600">
                            {erreur}
                        </p>
                    )}
                </div>
            </div>
        </fieldset>
    );
}
