import ComboboxRecherche, { TAILLE_PAGE, type ElementConnu, type StyleOption, type TextesCombobox } from '@/components/ComboboxRecherche';
import { api } from '@/lib/api';
import { EN_FRANCAIS } from '@/pages/tresorerie/commun';
import type { Paginated } from '@/types';

/** Un compte du plan tel que GET /compta/comptes le rend. */
interface ComptePlan {
    id: number;
    code: string;
    label: string;
    classe: number;
    is_active: boolean;
}

/** Ce que le sélecteur manipule : `name` est le libellé du compte (ElementConnu). */
export interface CompteContrepartie extends ElementConnu {
    code: string;
    classe: number;
}

/**
 * Les comptes qu'une dépense ou une recette peut viser — la règle du serveur
 * (OperationsDiversesService::contrepartie), appliquée d'avance pour ne pas
 * proposer ce qu'il refusera : classes 1, 2, 4, 6 et 7, actifs, sauf les
 * 441x (fournisseurs et comptes rattachés), qui fausseraient l'encours d'un
 * tiers, le résultat et le report à nouveau (116, 118, 119 : la clôture seule
 * y écrit), les amortissements et provisions (28, 29 : des écritures
 * d'inventaire). Les clients (3421) sont déjà hors des classes admises. Le serveur
 * reste juge : un compte mappé autrement serait refusé à l'envoi, sous le
 * champ.
 */
const admis = (c: ComptePlan) =>
    c.is_active && [1, 2, 4, 6, 7].includes(c.classe) && !c.code.startsWith('441') && !/^(11[689]|2[89])/.test(c.code);

const versElement = (c: ComptePlan): CompteContrepartie => ({ id: c.id, name: c.label, code: c.code, classe: c.classe });

/**
 * Le plan n'est pas paginé côté serveur (quelques centaines de comptes) : il
 * cherche par code ou libellé, et l'on n'en garde que la première page — de
 * quoi reconnaître un compte, comme pour les tiers.
 */
function optionsRecherche(terme: string) {
    return {
        queryKey: ['selecteur-contrepartie', terme],
        queryFn: async (): Promise<Paginated<CompteContrepartie>> => {
            const comptes = (
                await api.get<{ data: ComptePlan[] }>('/compta/comptes', {
                    ...EN_FRANCAIS,
                    params: { search: terme === '' ? undefined : terme },
                })
            ).data.data.filter(admis);

            return {
                data: comptes.slice(0, TAILLE_PAGE).map(versElement),
                meta: { current_page: 1, last_page: 1, per_page: TAILLE_PAGE, total: comptes.length },
            };
        },
        networkMode: 'always' as const,
    };
}

/** Relecture d'un compte venu d'ailleurs : rare, l'appelant fournit presque toujours `connu`. */
function optionsFiche(id: number | null) {
    return {
        queryKey: ['selecteur-contrepartie-fiche', id],
        queryFn: async (): Promise<CompteContrepartie> => {
            const compte = (await api.get<{ data: ComptePlan[] }>('/compta/comptes', EN_FRANCAIS)).data.data.find((c) => c.id === id);
            if (!compte) throw new Error('Compte introuvable');

            return versElement(compte);
        },
    };
}

const TEXTES: TextesCombobox = {
    placeholder: 'Code ou libellé du compte (6131, loyer…)',
    requis: 'Choisissez un compte dans la liste.',
    introuvable: (id) => `Compte introuvable (n° ${id})`,
    numero: (id) => `Compte n° ${id}`,
    aucunResultat: (terme) => `Aucun compte admis ne correspond à « ${terme} ».`,
    aucunAProposer: 'Aucun compte à proposer.',
    tropDeResultats: (total) => `${total} comptes trouvés : précisez la recherche pour voir les autres.`,
    nomListe: 'Comptes proposés',
    annonce: (n) => (n === 1 ? '1 compte proposé.' : `${n} comptes proposés.`),
};

const rendreOption = (c: CompteContrepartie, s: StyleOption) => (
    <>
        <span className="shrink-0 font-mono text-xs">{c.code}</span>
        <span className="min-w-0 flex-1 truncate">{c.name}</span>
        <span className={`shrink-0 text-xs ${s.secondaire}`}>classe {c.classe}</span>
    </>
);

/**
 * La contrepartie d'une dépense ou d'une recette prise dans le PLAN, quand
 * aucune catégorie rapide ne convient (un sous-compte créé par le comptable,
 * une immobilisation payée comptant…). Écran resté en français.
 */
export default function SelecteurContrepartie({
    id,
    value,
    connu,
    onChange,
    invalide,
    decritPar,
}: {
    id: string;
    value: number | null;
    connu: CompteContrepartie | null;
    onChange: (id: number | null, compte: CompteContrepartie | null) => void;
    invalide: boolean;
    decritPar?: string;
}) {
    return (
        <ComboboxRecherche<CompteContrepartie>
            id={id}
            value={value}
            onChange={onChange}
            recherche={optionsRecherche}
            fiche={optionsFiche}
            rendreOption={rendreOption}
            textes={TEXTES}
            connu={connu}
            required
            traduire={false}
            // Entrée sur la liste fermée l'ouvre au lieu d'enregistrer le
            // formulaire à moitié rempli.
            entreeOuvre
            largeurListe="min-w-full"
            aria-invalid={invalide}
            aria-describedby={decritPar}
        />
    );
}
