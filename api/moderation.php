<?php
/**
 * Page d'administration de Spot : https://spot.maxofficine.fr/moderation
 *
 * Onglets :
 *  - Vidéos tuto : ordre, titre, période de passage, masquer, ajouter une vidéo ;
 *  - Ouverture : image ou animation à l'ouverture de Spot entre deux dates ;
 *  - Messages : fenêtre affichée une fois à l'ouverture de Spot ;
 *  - Reçus : messages écrits depuis l'appli (Paramètres > Contact) ;
 *  - Sorties : modération des « Sorties Spot » (signalements, effacement,
 *    appareils bloqués) ;
 *  - Comptes : mot de passe, comptes de modération, journal des actions ;
 *  - lien vers /stats (détail des plantages visible une fois connecté).
 *
 * Accès par identifiant et mot de passe (voir admin.inc.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/admin.inc.php';
require_once __DIR__ . '/sorties.php';
require_once __DIR__ . '/tutos.inc.php';
require_once __DIR__ . '/annonces.inc.php';
require_once __DIR__ . '/contact.inc.php';
$config = (array) require __DIR__ . '/config.php';

$moi = admin_exiger($config);
$comptes = Comptes::ouvrir($config);
$db = $comptes->db;
$vue = (string) ($_GET['vue'] ?? $_POST['vue'] ?? 'tutos');
if (!isset(admin_onglets()[$vue])) $vue = 'tutos';

try {
    $s = Sorties::ouvrir($config);
} catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Base indisponible, réessayez dans un instant.\n";
    exit;
}
$tutos = new Tutos($db);
$annonces = new Annonces($db);
$contacts = new Contacts($db);

/** Renvoie vers la page (évite de renvoyer le formulaire en rechargeant). */
function retour(string $vue, string $ok = '', string $erreur = '', string $ancre = ''): never
{
    $q = ['vue' => $vue];
    if ($ok !== '') $q['ok'] = $ok;
    if ($erreur !== '') $q['erreur'] = $erreur;
    header('Location: moderation.php?' . http_build_query($q) . ($ancre !== '' ? "#$ancre" : ''), true, 303);
    exit;
}

/** Lien https facultatif. */
function lien_propre(string $v): ?string
{
    $v = trim($v);
    return $v !== '' && preg_match('#^https://[^\s<>"]{3,290}$#', $v) ? $v : null;
}

// ---------------------------------------------------------------- actions
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $p = fn(string $k) => (string) ($_POST[$k] ?? '');
    $id = $p('id');
    $debut = admin_date($p('debut'));
    $fin = admin_date($p('fin'));
    if ($debut && $fin && $fin < $debut) retour($vue, '', 'La date de fin est avant la date de début.');
    try {
        switch ($action) {
            // Sorties (comme avant)
            case 'ignorer': $s->ignorer($id); $comptes->noter("Sortie $id : signalement ignoré"); retour('sorties', 'Signalement ignoré.');
            case 'retirer': $s->retirer($id); $comptes->noter("Sortie $id : effacée"); retour('sorties', 'Sortie effacée.');
            case 'bloquer':
                $s->bloquer($id, $p('raison') ?: 'Contenu signalé');
                $comptes->noter("Sortie $id : retirée, appareil bloqué");
                retour('sorties', 'Sortie retirée et appareil bloqué.');
            case 'debloquer':
                $s->debloquer($p('appareil'));
                $comptes->noter('Appareil ' . substr($p('appareil'), 0, 10) . '… débloqué');
                retour('sorties', 'Appareil débloqué.');

            // Vidéos tuto
            case 'tuto_monter':
            case 'tuto_descendre':
                $tutos->deplacer($p('fichier'), $action === 'tuto_monter' ? -1 : 1);
                $comptes->noter('Tuto ' . $p('fichier') . ($action === 'tuto_monter' ? ' monté' : ' descendu'));
                retour('tutos', '', '', 't-' . $p('fichier'));
            case 'tuto_regler':
                $tutos->regler($p('fichier'), $p('titre'), $debut, $fin, $p('masque') === '1', (int) ($p('passages') !== '' ? $p('passages') : 1));
                $comptes->noter('Tuto ' . $p('fichier') . ' réglé : « ' . $p('titre') . ' »'
                    . ($debut || $fin ? ' du ' . ($debut ?? '…') . ' au ' . ($fin ?? '…') : '') . ($p('masque') === '1' ? ', masqué' : '')
                    . ', ' . (int) $p('passages') . ' passage(s) à l\'ouverture');
                retour('tutos', 'Réglages enregistrés.', '', 't-' . $p('fichier'));
            case 'tuto_effacer':
                if ($tutos->effacer($p('fichier'))) {
                    $comptes->noter('Tuto ' . $p('fichier') . ' effacé');
                    retour('tutos', 'Vidéo effacée.');
                }
                retour('tutos', '', 'Seules les vidéos ajoutées ici peuvent être effacées ; les autres se masquent.');
            case 'tuto_ajouter':
                $titre = trim($p('titre'));
                if ($titre === '') retour('tutos', '', 'Donnez un titre à la vidéo (il apparaît dans le menu Tuto).');
                $v = medias_verifier_envoi($_FILES['video'] ?? [], false);
                if (isset($v['erreur'])) retour('tutos', '', $v['erreur']);
                $nom = $tutos->ajouter((string) $_FILES['video']['tmp_name'], $titre, (int) $v['octets'], $debut, $fin);
                $comptes->noter("Tuto ajouté : $nom (« $titre »)");
                retour('tutos', "Vidéo ajoutée : $nom." . ($v['avert'] ? "\n" . implode("\n", $v['avert']) : ''), '', "t-$nom");

            // Ouverture temporaire
            case 'ouverture_ajouter':
                if (!$debut || !$fin) retour('ouverture', '', 'Indiquez la date de début et la date de fin.');
                $v = medias_verifier_envoi($_FILES['media'] ?? [], true);
                if (isset($v['erreur'])) retour('ouverture', '', $v['erreur']);
                $duree = max(2, min(15, (int) $p('duree') ?: 4));
                $n = $annonces->creerOuverture((string) $_FILES['media']['tmp_name'], $v, trim($p('titre')), $duree, $debut, $fin, $moi['identifiant']);
                $comptes->noter("Ouverture n° $n ajoutée ({$v['type']}) du $debut au $fin");
                retour('ouverture', 'Ouverture enregistrée.' . ($v['avert'] ? "\n" . implode("\n", $v['avert']) : ''));
            case 'ouverture_regler':
                if (!$debut || !$fin) retour('ouverture', '', 'Indiquez la date de début et la date de fin.');
                $annonces->modifierOuverture((int) $id, trim($p('titre')), max(2, min(15, (int) $p('duree') ?: 4)), $debut, $fin, $p('masque') === '1');
                $comptes->noter("Ouverture n° $id réglée du $debut au $fin" . ($p('masque') === '1' ? ', masquée' : ''));
                retour('ouverture', 'Réglages enregistrés.');
            case 'ouverture_effacer':
                $annonces->effacer((int) $id);
                $comptes->noter("Ouverture n° $id effacée");
                retour('ouverture', 'Ouverture effacée.');

            // Messages
            case 'message_ajouter':
            case 'message_regler':
                $titre = trim($p('titre'));
                $texte = trim($p('texte'));
                if ($titre === '' || $texte === '') retour('messages', '', 'Le titre et le texte sont obligatoires.');
                if (mb_strlen($titre) > 120 || mb_strlen($texte) > 2000) retour('messages', '', 'Message trop long (titre 120 signes, texte 2000).');
                $lien = lien_propre($p('lien'));
                if ($p('lien') !== '' && $lien === null) retour('messages', '', 'Le lien doit commencer par https://');
                if ($action === 'message_ajouter') {
                    $n = $annonces->creerMessage($titre, $texte, $lien, $debut ?? date('Y-m-d'), $fin, $moi['identifiant']);
                    $comptes->noter("Message n° $n ajouté : « $titre »");
                    retour('messages', 'Message enregistré.');
                }
                $annonces->modifierMessage((int) $id, $titre, $texte, $lien, $debut, $fin, $p('masque') === '1');
                $comptes->noter("Message n° $id modifié : « $titre »" . ($p('masque') === '1' ? ', masqué' : ''));
                retour('messages', 'Message modifié.');
            case 'message_effacer':
                $annonces->effacer((int) $id);
                $comptes->noter("Message n° $id effacé");
                retour('messages', 'Message effacé.');

            // Messages reçus
            case 'recu_lu':
            case 'recu_nonlu':
                $contacts->marquer((int) $id, $action === 'recu_lu');
                retour('recus', '', '', "r-$id");
            case 'recu_effacer':
                $contacts->effacer((int) $id);
                $comptes->noter("Message reçu n° $id effacé");
                retour('recus', 'Message effacé.');

            // Comptes
            case 'mot_changer':
                $u = $comptes->compte($moi['identifiant']);
                if (!$u || !password_verify($p('actuel'), $u['hash'])) retour('comptes', '', 'Mot de passe actuel incorrect.');
                if (strlen($p('nouveau')) < ADMIN_MOT_MIN) retour('comptes', '', 'Nouveau mot de passe trop court (' . ADMIN_MOT_MIN . ' signes au moins).');
                if ($p('nouveau') !== $p('confirmation')) retour('comptes', '', 'Les deux nouveaux mots de passe ne sont pas identiques.');
                $comptes->changerMot($moi['identifiant'], $p('nouveau'));
                $comptes->noter('Mot de passe changé');
                $comptes->connecter((array) $comptes->compte($moi['identifiant']));
                retour('comptes', 'Mot de passe changé. Vos autres connexions sont fermées.');
            case 'compte_creer':
                $ident = strtolower(trim($p('identifiant')));
                if (!preg_match('/^[a-z0-9._-]{2,40}$/', $ident)) retour('comptes', '', 'Identifiant : 2 à 40 lettres minuscules, chiffres, point, tiret.');
                if ($comptes->compte($ident) || $ident === 'admin') retour('comptes', '', 'Cet identifiant existe déjà.');
                if (strlen($p('mot')) < ADMIN_MOT_MIN) retour('comptes', '', 'Mot de passe trop court (' . ADMIN_MOT_MIN . ' signes au moins).');
                $comptes->creer($ident, $p('mot'));
                $comptes->noter("Compte « $ident » créé");
                retour('comptes', "Compte « $ident » créé. Transmettez-lui son mot de passe de vive voix ou par SMS.");
            case 'compte_mot':
                $ident = $p('identifiant');
                if ($ident === 'admin' || $ident === $moi['identifiant']) retour('comptes', '', 'Ce mot de passe se change dans « Mon mot de passe ».');
                if (!$comptes->compte($ident)) retour('comptes', '', 'Compte inconnu.');
                if (strlen($p('mot')) < ADMIN_MOT_MIN) retour('comptes', '', 'Mot de passe trop court (' . ADMIN_MOT_MIN . ' signes au moins).');
                $comptes->changerMot($ident, $p('mot'));
                $comptes->noter("Mot de passe de « $ident » remplacé");
                retour('comptes', "Nouveau mot de passe pour « $ident ».");
            case 'compte_supprimer':
                $ident = $p('identifiant');
                if ($ident === 'admin') retour('comptes', '', 'Le compte principal ne peut pas être supprimé.');
                $comptes->supprimer($ident);
                $comptes->noter("Compte « $ident » supprimé");
                if ($ident === $moi['identifiant']) {
                    admin_poser_cookie('', 1);
                    header('Location: moderation.php', true, 303);
                    exit;
                }
                retour('comptes', "Compte « $ident » supprimé.");
        }
    } catch (Throwable $e) {
        error_log('moderation: ' . $e->getMessage());
        retour($vue, '', 'Erreur du serveur : action non faite.');
    }
    retour($vue);
}

// ---------------------------------------------------------------- affichage
$h = 'admin_h';
$signales = $s->signalements();
$titres = ['tutos' => 'Vidéos tuto', 'ouverture' => 'Ouverture de Spot', 'messages' => 'Messages', 'recus' => 'Messages reçus',
    'sorties' => 'Sorties : modération', 'comptes' => 'Comptes'];
admin_entete($titres[$vue], $moi, $vue, ['sorties' => count($signales), 'recus' => $contacts->nonLus()]);
if (($_GET['ok'] ?? '') !== ''): ?><p class="ok"><?= nl2br($h($_GET['ok'])) ?></p><?php endif;
if (($_GET['erreur'] ?? '') !== ''): ?><p class="erreur"><?= $h($_GET['erreur']) ?></p><?php endif;

/** Bouton seul dans son formulaire. */
$bouton = fn(string $action, array $champs, string $texte, string $classe = '', string $confirmer = '') =>
    '<form method="post" action="moderation.php?vue=' . $vue . '">' . admin_champs($action, $champs)
    . '<button class="' . $classe . '"' . ($confirmer !== '' ? ' onclick="return confirm(\'' . $h($confirmer) . '\')"' : '')
    . '>' . $texte . '</button></form>';

/** Champs « du … au … ». */
$periode = fn(?string $debut, ?string $fin, bool $obligatoire = false) =>
    '<label>Du<br><input type="date" name="debut" value="' . $h($debut) . '"' . ($obligatoire ? ' required' : '') . '></label>'
    . '<label>Au (inclus)<br><input type="date" name="fin" value="' . $h($fin) . '"' . ($obligatoire ? ' required' : '') . '></label>';

$etiquette = function (bool $masque, ?string $debut, ?string $fin) use ($h): string {
    [$code, $texte] = admin_etat($masque, $debut, $fin);
    return '<span class="etat ' . $code . '">' . $h($texte) . '</span>';
};

// ------------------------------------------------ Vidéos tuto
if ($vue === 'tutos'):
    $liste = $tutos->toutes();
    $enLigne = count(array_filter($liste, fn($t) => admin_etat($t['masque'], $t['debut'], $t['fin'])[0] === 'enligne'));
?>
<p class="aide">L'ordre est celui du menu Paramètres &gt; Tuto et, à partir de la version 2.25, celui de l'ouverture
de Spot : une vidéo par lancement, à tour de rôle. « Passages » : 0 la garde seulement dans le menu Tuto, 2 la fait
revenir une deuxième fois (après le premier tour). La 2.24 joue une vidéo au hasard parmi celles en ligne.
Une vidéo hors de ses dates ou masquée disparaît des téléphones au lancement suivant, et revient toute seule à sa date.
<?= $enLigne ?> en ligne aujourd'hui (<?= TUTOS_MAX ?> au plus, les suivantes attendent).</p>
<?php $ordre = $tutos->pourAppli()['ouverture']; if ($ordre):
    $titresParFichier = array_column($liste, 'titre', 'fichier'); ?>
<p class="aide"><b>Ordre à l'ouverture :</b> <?= $h(implode(' → ', array_map(fn($f) => $titresParFichier[$f] ?? $f, $ordre))) ?>, puis on recommence.</p>
<?php endif; ?>
<?php foreach ($liste as $k => $t): ?>
<div class="carte" id="t-<?= $h($t['fichier']) ?>">
  <div class="ligne" style="padding:0">
    <div><b><?= $k + 1 ?>. <?= $h($t['titre']) ?></b> <?= $etiquette($t['masque'], $t['debut'], $t['fin']) ?>
      <div class="info"><?= $h($t['fichier']) ?> · <?= medias_mo($t['octets']) ?> · <?= $t['envoye'] ? 'ajoutée ici' : 'du dépôt' ?>
        · <?= $t['passages'] === 0 ? 'menu Tuto seulement' : ($t['passages'] === 1 ? '1 passage à l\'ouverture' : $t['passages'] . ' passages à l\'ouverture') ?></div></div>
    <div class="actions" style="margin-top:0">
      <?= str_replace('<button', '<button title="Monter"' . ($k === 0 ? ' disabled' : ''), $bouton('tuto_monter', ['fichier' => $t['fichier']], '▲')) ?>
      <?= str_replace('<button', '<button title="Descendre"' . ($k === count($liste) - 1 ? ' disabled' : ''), $bouton('tuto_descendre', ['fichier' => $t['fichier']], '▼')) ?>
    </div>
  </div>
  <details><summary class="info" style="cursor:pointer;margin-top:8px">Régler / voir</summary>
    <video class="apercu" src="animations/<?= $h($t['fichier']) ?>" controls muted preload="none"></video>
    <form method="post" action="moderation.php?vue=tutos" class="grille">
      <?= admin_champs('tuto_regler', ['fichier' => $t['fichier']]) ?>
      <label>Titre<br><input name="titre" value="<?= $h($t['titre']) ?>" maxlength="120" size="28"></label>
      <?= $periode($t['debut'], $t['fin']) ?>
      <label>Passages à l'ouverture<br><select name="passages"><?php for ($n = 0; $n <= 3; $n++): ?>
        <option value="<?= $n ?>" <?= $t['passages'] === $n ? 'selected' : '' ?>><?= $n === 0 ? '0 (menu Tuto seulement)' : $n ?></option><?php endfor; ?></select></label>
      <label><input type="checkbox" name="masque" value="1" <?= $t['masque'] ? 'checked' : '' ?>> Masquer</label>
      <button class="jaune">Enregistrer</button>
    </form>
    <?php if ($t['envoye']): ?><div class="actions"><?= $bouton('tuto_effacer', ['fichier' => $t['fichier']], 'Effacer la vidéo', 'rouge', 'Effacer cette vidéo du serveur ?') ?></div><?php endif; ?>
  </details>
</div>
<?php endforeach; ?>
<h2>Ajouter une vidéo</h2>
<form method="post" action="moderation.php?vue=tutos" enctype="multipart/form-data" class="carte">
  <?= admin_champs('tuto_ajouter') ?>
  <div class="grille">
    <label>Vidéo MP4<br><input type="file" name="video" accept="video/mp4" required></label>
    <label>Titre dans le menu Tuto<br><input name="titre" maxlength="120" size="28" required></label>
    <?= $periode(null, null) ?>
  </div>
  <p class="aide">MP4 en H.264, couleurs yuv420p, en hauteur, sans son, 15 Mo au plus (visez moins de 6 Mo).
  Le serveur vérifie et refuse les autres formats. Dates facultatives. La vidéo s'ajoute en fin de liste.</p>
  <button class="jaune">Envoyer</button>
</form>

<?php // ------------------------------------------------ Ouverture
elseif ($vue === 'ouverture'):
    $liste = $annonces->liste('ouverture'); ?>
<p class="aide">Une image ou une animation jouée à l'ouverture de Spot <b>à la place</b> de la vidéo tuto, pendant une
période. Le téléphone la télécharge à l'avance et la montre aux bonnes dates, même sans réseau ; à la date de fin,
l'ouverture habituelle revient. Si deux périodes se chevauchent, la plus récente passe.
<b>Il faut la version 2.25 de l'appli</b> (les versions plus anciennes l'ignorent).</p>
<?php if (!$liste): ?><p class="vide">Aucune ouverture programmée.</p><?php endif; ?>
<?php foreach ($liste as $a): ?>
<div class="carte">
  <b><?= $h($a['titre'] ?: 'Ouverture n° ' . $a['id']) ?></b> <?= $etiquette((bool) $a['masque'], $a['debut'], $a['fin']) ?>
  <div class="info"><?= $a['media'] === 'image' ? 'Image, affichée ' . (int) $a['duree'] . ' s' : 'Animation' ?> · <?= medias_mo((int) $a['octets']) ?>
    · ajoutée par <?= $h($a['auteur']) ?> le <?= date('d/m/Y', (int) $a['cree']) ?></div>
  <?php if ($a['media'] === 'image'): ?><img class="apercu" src="medias/accueil/<?= $h($a['fichier']) ?>" alt="">
  <?php else: ?><video class="apercu" src="medias/accueil/<?= $h($a['fichier']) ?>" controls muted preload="metadata"></video><?php endif; ?>
  <form method="post" action="moderation.php?vue=ouverture" class="grille">
    <?= admin_champs('ouverture_regler', ['id' => $a['id']]) ?>
    <label>Nom (pour vous)<br><input name="titre" value="<?= $h($a['titre']) ?>" maxlength="120"></label>
    <?= $periode($a['debut'], $a['fin'], true) ?>
    <?php if ($a['media'] === 'image'): ?><label>Durée (s)<br><input type="number" name="duree" min="2" max="15" value="<?= (int) $a['duree'] ?>" style="width:70px"></label><?php endif; ?>
    <label><input type="checkbox" name="masque" value="1" <?= $a['masque'] ? 'checked' : '' ?>> Masquer</label>
    <button class="jaune">Enregistrer</button>
  </form>
  <div class="actions"><?= $bouton('ouverture_effacer', ['id' => $a['id']], 'Effacer', 'rouge', 'Effacer cette ouverture ?') ?></div>
</div>
<?php endforeach; ?>
<h2>Programmer une ouverture</h2>
<form method="post" action="moderation.php?vue=ouverture" enctype="multipart/form-data" class="carte">
  <?= admin_champs('ouverture_ajouter') ?>
  <div class="grille">
    <label>Image (JPEG, PNG, WebP) ou vidéo MP4<br><input type="file" name="media" accept="image/jpeg,image/png,image/webp,video/mp4" required></label>
    <label>Nom (pour vous)<br><input name="titre" maxlength="120" placeholder="Noël 2026"></label>
    <?= $periode(null, null, true) ?>
    <label>Image affichée (s)<br><input type="number" name="duree" min="2" max="15" value="4" style="width:70px"></label>
  </div>
  <p class="aide">Image : en hauteur (format téléphone), 3 Mo au plus. Vidéo : mêmes règles que les tutos.</p>
  <button class="jaune">Enregistrer</button>
</form>

<?php // ------------------------------------------------ Messages
elseif ($vue === 'messages'):
    $liste = $annonces->liste('message'); ?>
<p class="aide">Une fenêtre s'affiche à l'ouverture de Spot, <b>une seule fois</b> par téléphone, entre les deux dates
(sans date de fin : tant que le message n'est pas masqué). Modifier un message déjà vu ne le réaffiche pas :
pour une nouvelle annonce, créez un nouveau message. <b>Il faut la version 2.25 de l'appli.</b></p>
<?php if (!$liste): ?><p class="vide">Aucun message.</p><?php endif; ?>
<?php foreach ($liste as $a): ?>
<div class="carte">
  <b><?= $h($a['titre']) ?></b> <?= $etiquette((bool) $a['masque'], $a['debut'], $a['fin']) ?>
  <div class="info">n° <?= (int) $a['id'] ?> · écrit par <?= $h($a['auteur']) ?> le <?= date('d/m/Y', (int) $a['cree']) ?></div>
  <details><summary class="info" style="cursor:pointer;margin-top:8px">Modifier</summary>
  <form method="post" action="moderation.php?vue=messages">
    <?= admin_champs('message_regler', ['id' => $a['id']]) ?>
    <div class="grille"><label>Titre<br><input name="titre" value="<?= $h($a['titre']) ?>" maxlength="120" size="32" required></label></div>
    <label style="display:block;margin-top:8px">Texte<br><textarea name="texte" maxlength="2000" required><?= $h($a['texte']) ?></textarea></label>
    <div class="grille">
      <label>Lien (facultatif)<br><input name="lien" value="<?= $h($a['lien']) ?>" placeholder="https://…" size="32"></label>
      <?= $periode($a['debut'], $a['fin']) ?>
      <label><input type="checkbox" name="masque" value="1" <?= $a['masque'] ? 'checked' : '' ?>> Masquer</label>
      <button class="jaune">Enregistrer</button>
    </div>
  </form>
  </details>
  <div class="fiche" style="margin-top:8px"><?= $h($a['texte']) ?></div>
  <div class="actions"><?= $bouton('message_effacer', ['id' => $a['id']], 'Effacer', 'rouge', 'Effacer ce message ?') ?></div>
</div>
<?php endforeach; ?>
<h2>Nouveau message</h2>
<form method="post" action="moderation.php?vue=messages" class="carte">
  <?= admin_champs('message_ajouter') ?>
  <div class="grille"><label>Titre<br><input name="titre" maxlength="120" size="32" required></label></div>
  <label style="display:block;margin-top:8px">Texte<br><textarea name="texte" maxlength="2000" required></textarea></label>
  <div class="grille">
    <label>Lien (facultatif)<br><input name="lien" placeholder="https://…" size="32"></label>
    <?= $periode(date('Y-m-d'), null) ?>
    <button class="jaune">Enregistrer</button>
  </div>
</form>

<?php // ------------------------------------------------ Reçus
elseif ($vue === 'recus'):
    $liste = $contacts->liste(); ?>
<p class="aide">Messages écrits depuis l'appli (Paramètres &gt; Contact, version 2.25 et plus). Limites : 3 en 10 minutes
et 10 par jour depuis une même adresse. Effacés tout seuls au bout d'un an.</p>
<?php if (!$liste): ?><p class="vide">Aucun message reçu.</p><?php endif; ?>
<?php foreach ($liste as $m): ?>
<div class="carte" id="r-<?= (int) $m['id'] ?>" style="<?= $m['lu'] ? 'opacity:.6' : 'border-left:3px solid #ffd400' ?>">
  <div class="info"><?= date('d/m/Y H:i', (int) $m['cree']) ?> · Spot <?= $h($m['version'] ?: '?') ?> · <?= $h($m['plateforme'] ?: '?') ?>
    <?= $m['contact'] ? ' · contact : <b>' . $h($m['contact']) . '</b>' : ' · sans contact' ?></div>
  <div class="fiche" style="color:#eee;margin-top:6px"><?= $h($m['texte']) ?></div>
  <div class="actions">
    <?= $m['lu'] ? $bouton('recu_nonlu', ['id' => $m['id']], 'Marquer non lu') : $bouton('recu_lu', ['id' => $m['id']], 'Marquer lu', 'jaune') ?>
    <?= $bouton('recu_effacer', ['id' => $m['id']], 'Effacer', 'rouge', 'Effacer ce message ?') ?>
  </div>
</div>
<?php endforeach; ?>

<?php // ------------------------------------------------ Sorties
elseif ($vue === 'sorties'):
    $bloques = $s->bloques();
    $toutes = $s->liste(); ?>
<h2>Sorties signalées (<?= count($signales) ?>)</h2>
<?php if (!$signales): ?><p class="vide">Aucun signalement en attente.</p><?php endif; ?>
<?php foreach ($signales as $r):
    $f = (array) json_decode($r['fiche'], true); ?>
<div class="carte">
  <b><?= $h($f['nom'] ?? 'Sortie') ?></b> · <?= $h($r['date_sortie']) ?> · publiée le <?= date('d/m H:i', (int) $r['cree']) ?>
  · <?= (int) $r['n'] ?> signalement(s)
  <div class="motifs"><?= $h(trim((string) $r['motifs']) ?: '(sans motif)') ?></div>
  <div class="fiche"><?= $h(implode("\n", array_filter([
      isset($f['participants']) ? 'Participants : ' . $f['participants'] : '',
      $f['meteo_commentaire'] ?? '', $f['avalanches'] ?? '', $f['commentaire'] ?? '',
  ]))) ?></div>
  <div class="photos"><?php for ($i = 0; $i < (int) $r['photos']; $i++): ?><img src="index.php?r=sortie_photo_voir&id=<?= $h($r['id']) ?>&n=<?= $i ?>" alt=""><?php endfor; ?></div>
  <div class="actions">
    <?= $bouton('ignorer', ['id' => $r['id']], 'Ignorer le signalement') ?>
    <?= $bouton('retirer', ['id' => $r['id']], 'Retirer la sortie', '', 'Effacer cette sortie du serveur ?') ?>
    <?= $bouton('bloquer', ['id' => $r['id'], 'raison' => 'Contenu signalé'], 'Retirer et bloquer l\'appareil', 'rouge', 'Effacer cette sortie du serveur ?') ?>
  </div>
</div>
<?php endforeach; ?>
<h2>Toutes les sorties publiées (<?= count($toutes) ?>)</h2>
<?php if (!$toutes): ?><p class="vide">Aucune sortie publiée en ce moment.</p><?php endif; ?>
<?php foreach ($toutes as $t): ?>
<div class="carte ligne">
  <div><b><a href="/sortie?id=<?= $h($t['id']) ?>" target="_blank" rel="noopener"><?= $h($t['nom'] ?? 'Sortie') ?></a></b>
    <div class="info"><?= $h(implode(' · ', array_filter([
        (string) $t['date'], $t['massif'] ?? '', isset($t['denivele']) ? $t['denivele'] . ' m' : '',
        'publiée le ' . date('d/m H:i', strtotime($t['publie'])),
        $t['photos'] ? $t['photos'] . ' photo(s)' : '', $t['trace'] ? 'avec trace' : 'sans trace',
    ]))) ?></div></div>
  <div class="actions" style="margin-top:0">
    <?= $bouton('retirer', ['id' => $t['id']], 'Effacer', 'rouge', 'Effacer cette sortie du serveur ?') ?>
  </div>
</div>
<?php endforeach; ?>
<h2>Appareils bloqués (<?= count($bloques) ?>)</h2>
<?php if (!$bloques): ?><p class="vide">Aucun.</p><?php endif; ?>
<?php foreach ($bloques as $b): ?>
<div class="carte">Bloqué le <?= date('d/m/Y', (int) $b['cree']) ?> · <?= $h($b['raison']) ?> · n° <?= $h(substr($b['appareil'], 0, 10)) ?>…
  <div class="actions"><?= $bouton('debloquer', ['appareil' => $b['appareil']], 'Débloquer') ?></div></div>
<?php endforeach; ?>

<?php // ------------------------------------------------ Comptes
elseif ($vue === 'comptes'):
    $liste = $comptes->liste(); ?>
<h2>Mon mot de passe</h2>
<form method="post" action="moderation.php?vue=comptes" class="carte grille">
  <?= admin_champs('mot_changer') ?>
  <input type="text" name="identifiant" value="<?= $h($moi['identifiant']) ?>" autocomplete="username" hidden>
  <label>Mot de passe actuel<br><input type="password" name="actuel" autocomplete="current-password" required></label>
  <label>Nouveau (<?= ADMIN_MOT_MIN ?> signes au moins)<br><input type="password" name="nouveau" minlength="<?= ADMIN_MOT_MIN ?>" autocomplete="new-password" required></label>
  <label>Encore une fois<br><input type="password" name="confirmation" minlength="<?= ADMIN_MOT_MIN ?>" autocomplete="new-password" required></label>
  <button class="jaune">Changer</button>
</form>
<h2>Comptes (<?= count($liste) ?>)</h2>
<p class="aide">Tous les comptes ont les mêmes droits. Le compte principal « admin » ne peut pas être supprimé,
et lui seul peut changer son mot de passe.</p>
<?php foreach ($liste as $u): ?>
<div class="carte ligne">
  <div><b><?= $h($u['identifiant']) ?></b><?= $u['identifiant'] === 'admin' ? ' · compte principal' : '' ?><?= $u['identifiant'] === $moi['identifiant'] ? ' · vous' : '' ?>
    <div class="info">créé le <?= date('d/m/Y', (int) $u['cree']) ?></div></div>
  <?php if ($u['identifiant'] !== 'admin' && $u['identifiant'] !== $moi['identifiant']): ?>
  <div class="actions" style="margin-top:0">
    <form method="post" action="moderation.php?vue=comptes" class="actions" style="margin-top:0">
      <?= admin_champs('compte_mot', ['identifiant' => $u['identifiant']]) ?>
      <input type="password" name="mot" minlength="<?= ADMIN_MOT_MIN ?>" placeholder="nouveau mot de passe" autocomplete="new-password" required>
      <button>Remplacer</button>
    </form>
    <?= $bouton('compte_supprimer', ['identifiant' => $u['identifiant']], 'Supprimer', 'rouge', 'Supprimer ce compte ?') ?>
  </div>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<h2>Créer un compte</h2>
<form method="post" action="moderation.php?vue=comptes" class="carte grille">
  <?= admin_champs('compte_creer') ?>
  <label>Identifiant<br><input name="identifiant" pattern="[a-z0-9._\-]{2,40}" autocapitalize="none" autocomplete="off" required></label>
  <label>Mot de passe (<?= ADMIN_MOT_MIN ?> signes au moins)<br><input type="password" name="mot" minlength="<?= ADMIN_MOT_MIN ?>" autocomplete="new-password" required></label>
  <button class="jaune">Créer</button>
</form>
<h2>Journal</h2>
<div class="carte info">
<?php foreach ($comptes->journal() as $j): ?>
  <div><?= date('d/m/Y H:i', (int) $j['quand']) ?> · <b><?= $h($j['qui']) ?></b> · <?= $h($j['quoi']) ?></div>
<?php endforeach; ?>
</div>
<?php endif;
admin_pied();
