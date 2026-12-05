<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Un disque `local` PROPRE À CE PROCESSUS, vidé à la fin du test.
 *
 * Storage::fake('local') écrit dans UN dossier commun
 * (storage/framework/testing/disks/local) qu'il vide à chaque appel : deux
 * suites lancées en même temps (SQLite et PostgreSQL, deux relectures en
 * parallèle) effacent les fichiers l'une de l'autre en plein test — d'où des
 * 404 et des « Access is denied » sans rapport avec le code testé. Un dossier
 * par processus et par test supprime ces faux échecs.
 */
trait DisqueLocalIsole
{
    private ?string $racineDisqueLocal = null;

    protected function isolerDisqueLocal(): void
    {
        $this->racineDisqueLocal = storage_path(
            'framework/testing/disks/local-'.getmypid().'-'.Str::lower(Str::random(8)),
        );

        Storage::set('local', Storage::createLocalDriver(['root' => $this->racineDisqueLocal]));

        $this->beforeApplicationDestroyed(function () {
            if ($this->racineDisqueLocal !== null) {
                File::deleteDirectory($this->racineDisqueLocal);
            }
        });
    }
}
