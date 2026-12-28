<?php
/** The review intents of both translation services, against in-memory stores. */
declare(strict_types=1);
require __DIR__ . '/translation_review_fixture.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-source-adapter.php';

$assertions = 0;
function review_assert(bool $condition, string $message): void {
    global $assertions;
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
}
function review_code($value, string $code, string $message): void {
    review_assert(is_wp_error($value) && $value->get_error_code() === $code, $message . ' (got ' . (is_wp_error($value) ? $value->get_error_code() : 'a result') . ')');
}
/* A run's writes are a model's, whatever credential submitted it */
review_person(true);
review_assert(true === IARF_Translation_Record::is_person(), 'a browser session with a nonce is a person');
review_assert(false === IARF_Translation_Record::as_model(static fn() => IARF_Translation_Record::is_person()), 'a run write is a model\'s inside the override');
review_assert(true === IARF_Translation_Record::is_person(), 'the override restores the person rule');
review_assert(false === IARF_Translation_Record::as_model(static fn() => IARF_Translation_Record::as_model(static fn() => IARF_Translation_Record::is_person())), 'a nested run write is a model\'s');

$review_kind = 'activity';
review_person(true);
$db = new Review_Service_DB();
$source = new Review_Activity_Source();
$service = new IARF_Activity_Translation_Service($db, $source);
$hash = hash('sha256', $source->body);
$save = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 0, 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć</p>')]], 7);
review_assert(is_array($save) && 'saved' === $save['result'], 'a person saves a feed post translation');
$head = $db->heads['61:pl'];
$state = json_decode($head['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('person' === $state['working']['written_as'] && 7 === $state['working']['written_by'], 'a browser session writes a person\'s text');
review_assert(1 === $save['working_revision'] && 0 === $save['active_revision'], 'a save raises the working revision only');

review_person(false);
$noop = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 1, 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć</p>')]], 7);
review_assert(is_array($noop) && 1 === $noop['working_revision'], 'an identical model save writes nothing');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('person' === $state['working']['written_as'], 'an identical model save cannot relabel a person\'s text');
$blocked = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 1, 'passages' => [review_passage('<p>Hello</p>', '<p>Inna</p>')]], 7);
review_code($blocked, 'review_person_version_present', 'a model cannot overwrite a person\'s working text');
review_assert('person_passage' === ($blocked->get_error_data()['passages'][0]['reason'] ?? ''), 'the refused passage names the person rule');
$replaced = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 1, 'replace_person_version' => true, 'passages' => [review_passage('<p>Hello</p>', '<p>Inna</p>')]], 7);
review_assert(is_array($replaced) && 2 === $replaced['working_revision'], 'replace_person_version lets the model save');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('model' === $state['working']['written_as'] && null === $state['working']['written_by'], 'the model\'s working text is a model\'s');

/* A person publishes; a model's publication must change a passage and protects the person's live text */
review_person(true);
$published = $service->review_write('publish', 61, 'pl', ['source_hash' => $hash, 'revision' => 2, 'as' => 'person', 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć</p>')]], 7);
review_assert(is_array($published) && 'published' === $published['result'] && 1 === $published['active_revision'], 'a person publishes the working text');
$version = $db->versions[0];
review_assert('review' === $version['mode'] && 7 === $version['accepted_by'] && 'person' === $version['accepted_via'], 'a person\'s publication records mode, accepter and way');
review_assert(null === $version['written_by'], 'a person publishing a model\'s working text records no person writer');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('review' === $state['active']['mode'] && (int) $state['active']['version_id'] === (int) $version['id'], 'the live slot points at its version');

review_person(false);
// Rule 2 is judged on the result: this passage is exactly the live text.
$same = $service->review_write('publish', 61, 'pl', ['source_hash' => $hash, 'revision' => 3, 'as' => 'model', 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć</p>')]], 7);
review_code($same, 'review_invalid_request', 'a model publication that changes nothing is refused');
review_assert(['passages'] === ($same->get_error_data()['fields'] ?? []), 'the empty publication names the passages field');
$changed = $service->review_write('publish', 61, 'pl', ['source_hash' => $hash, 'revision' => 3, 'as' => 'model', 'worker' => 'second-model', 'check' => ['note' => 'read twice', 'doubts' => []], 'passages' => [review_passage('<p>Hello</p>', '<p>Hej</p>')]], 7);
review_code($changed, 'review_person_version_present', 'a model cannot replace a person\'s live passage without the flag');
$replaced_live = $service->review_write('publish', 61, 'pl', ['source_hash' => $hash, 'revision' => 3, 'as' => 'model', 'replace_person_version' => true, 'worker' => 'second-model', 'check' => ['note' => 'read twice', 'doubts' => []], 'passages' => [review_passage('<p>Hello</p>', '<p>Hej</p>')]], 7);
review_assert(is_array($replaced_live) && 2 === $replaced_live['active_revision'], 'the flagged model publication goes live');
$model_version = $db->versions[1];
review_assert('model' === $model_version['mode'] && null === $model_version['accepted_by'] && 'second-model' === $model_version['worker'], 'a model version records its mode, no accepter and its worker');
review_assert('read twice' === ($model_version['machine_check']['note'] ?? null) && 7 === ($model_version['machine_check']['by'] ?? null), 'a publication\'s check is recorded on its version');

/* A separate check, a stale check, and the person's confirmation */
$live_version = (int) $model_version['id'];
$checked = $service->review_write('check', 61, 'pl', ['source_hash' => $hash, 'version' => $live_version, 'doubts' => ['body'], 'note' => 'one doubt'], 7);
review_assert(is_array($checked) && 'checked' === $checked['result'], 'a staff token records a check');
review_assert(2 === $checked['working_revision'] && 2 === $checked['active_revision'], 'a check raises no revision');
$stale = $service->review_write('check', 61, 'pl', ['source_hash' => $hash, 'version' => (int) $db->versions[0]['id'], 'doubts' => []], 7);
review_code($stale, 'review_conflict', 'a check on an old version is refused');
review_person(false, 7);
$stale_draft = $service->review_write('discard', 61, 'pl', ['source_hash' => $hash, 'revision' => 4, 'passages' => []], 7);
review_code($stale_draft, 'review_state_invalid', 'a publication leaves no draft for a model to discard');
review_person(true);
$confirm_state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
$stored_digest = $confirm_state['active']['source_digest'];
unset($confirm_state['active']['source_digest']);
$db->heads['61:pl']['state_json'] = json_encode($confirm_state, JSON_THROW_ON_ERROR);
$no_digest = $service->review_write('mark_reviewed', 61, 'pl', ['source_hash' => $hash, 'revision' => 4, 'passages' => []], 7);
review_code($no_digest, 'review_state_invalid', 'a live text without a stored digest is not confirmed');
$confirm_state['active']['source_digest'] = $stored_digest;
$db->heads['61:pl']['state_json'] = json_encode($confirm_state, JSON_THROW_ON_ERROR);
$confirmed = $service->review_write('mark_reviewed', 61, 'pl', ['source_hash' => $hash, 'revision' => 4, 'passages' => []], 7);
review_assert(is_array($confirmed) && 'confirmed' === $confirmed['result'], 'a person marks the live model text reviewed');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('review' === $state['active']['mode'] && 7 === $state['active']['accepted_by'] && 'person' === $state['active']['accepted_via'], 'a confirmation records the reviewer on the live text');
review_assert('model' === $db->versions[1]['mode'] && 7 === $db->versions[1]['accepted_by'], 'the version keeps how it went live and gains its accepter');

/* Withdrawal protects a person's live passage; discard, submit, accept, return and restore */
review_person(false);
$withdraw_blocked = $service->review_write('withdraw', 61, 'pl', ['source_hash' => $hash, 'revision' => 5, 'passages' => []], 7);
review_code($withdraw_blocked, 'review_person_version_present', 'a token cannot withdraw a person\'s live passage');
$withdraw = $service->review_write('withdraw', 61, 'pl', ['source_hash' => $hash, 'revision' => 5, 'replace_person_version' => true, 'passages' => []], 7);
review_assert(is_array($withdraw) && 'withdrawn' === $withdraw['result'] && 3 === $withdraw['active_revision'], 'a flagged withdrawal takes the text off the site');
review_assert(null !== $db->versions[1]['replaced_at'], 'a withdrawal closes the live version');

review_person(true);
$draft = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 6, 'passages' => [review_passage('<p>Hello</p>', '<p>Nowy</p>')]], 7);
review_assert(is_array($draft) && 4 === $draft['working_revision'], 'a person saves a fresh draft');
$submitted = $service->review_write('submit', 61, 'pl', ['source_hash' => $hash, 'revision' => 7, 'note' => 'please read', 'passages' => []], 7);
review_assert(is_array($submitted) && 'handed_in' === $submitted['result'], 'a person hands the draft in');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('in_review' === $state['working']['status'] && 7 === $state['working']['handed_in']['by'] && 'please read' === $state['working']['handed_in']['note'], 'the hand-in records who, how and the note');
$returned = $service->review_write('return', 61, 'pl', ['source_hash' => $hash, 'revision' => 8, 'note' => 'fix the title', 'passages' => []], 7);
review_assert(is_array($returned) && 'returned' === $returned['result'], 'an editor returns the hand-in');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('draft' === $state['working']['status'] && isset($state['working']['returned']) && !isset($state['working']['handed_in']), 'a return keeps the draft and records the note');
$resubmitted = $service->review_write('submit', 61, 'pl', ['source_hash' => $hash, 'revision' => 9, 'passages' => []], 7);
review_assert(is_array($resubmitted), 'the returned draft can be handed in again');
review_person(true, 9);
$accepted = $service->review_write('accept', 61, 'pl', ['source_hash' => $hash, 'revision' => 10, 'passages' => []], 9);
review_assert(is_array($accepted) && 'accepted' === $accepted['result'], 'another editor accepts the hand-in');
$accepted_version = $db->versions[ count($db->versions) - 1 ];
review_assert('review' === $accepted_version['mode'] && 9 === $accepted_version['accepted_by'] && 7 === $accepted_version['written_by'], 'acceptance records the reviewer as writer and the accepter');
review_person(false, 7);
$discard = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 12, 'replace_person_version' => true, 'passages' => [review_passage('<p>Hello</p>', '<p>Do wyrzucenia</p>')]], 7);
review_assert(is_array($discard), 'a model saves a draft to discard');
$gone = $service->review_write('discard', 61, 'pl', ['source_hash' => $hash, 'revision' => 13, 'passages' => []], 7);
review_assert(is_array($gone) && 'discarded' === $gone['result'], 'a model discards its draft');
$restored = $service->review_write('restore', 61, 'pl', ['source_hash' => $hash, 'revision' => 14, 'version' => (int) $accepted_version['id'], 'passages' => []], 7);
review_assert(is_array($restored) && 'restored' === $restored['result'], 'a version restores into the working text');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('draft' === $state['working']['status'] && str_contains((string) $state['working']['html'], 'Nowy'), 'a restore lays the version\'s text over the current English');

/* A publication clears the previous machine check and worker ----------------- */
$review_kind = 'activity';
review_person(false);
$db = new Review_Service_DB();
$source = new Review_Activity_Source();
$service = new IARF_Activity_Translation_Service($db, $source);
$hash = hash('sha256', '<p>Hello</p>');
$checked = $service->review_write('publish', 66, 'pl', ['source_hash' => $hash, 'revision' => 0, 'as' => 'model', 'worker' => 'model-one', 'check' => ['note' => 'first', 'doubts' => []], 'passages' => [review_passage('<p>Hello</p>', '<p>One</p>')]], 7);
review_assert(is_array($checked) && 'model-one' === $db->versions[0]['worker'], 'the first model publication keeps its worker');
$plain = $service->review_write('publish', 66, 'pl', ['source_hash' => $hash, 'revision' => 1, 'as' => 'model', 'passages' => [review_passage('<p>Hello</p>', '<p>Two</p>')]], 7);
review_assert(is_array($plain) && 2 === $plain['active_revision'], 'a second model publication goes live');
review_assert(null === $db->versions[1]['machine_check'] && null === $db->versions[1]['worker'], 'a publication without its own check clears the previous machine check and worker');

/* Events: two passages, a model's correction of one, and the person's other passage kept */
$review_kind = 'cal_event';
review_person(true);
$db = new Review_Service_DB();
$db->events[70] = review_event(70, 'English title', '<h2>Heading</h2><p>English body</p>');
$service = new IARF_Event_Translation_Service($db);
$class = 'IARF_Event_Translation_Service';
$hash = $class::source_hash_for($db->events[70]);
$title = review_passage('English title', 'Tytuł polski', 'title');
$description = review_passage('<h2>Heading</h2><p>English body</p>', '<h2>Nagłówek</h2><p>Treść polska</p>', 'description');
review_assert(is_array($service->review_write('save', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 0, 'passages' => [$title, $description]], 7)), 'a person saves both event passages');
$saved = $service->review_write('publish', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 1, 'as' => 'person', 'passages' => []], 7);
review_assert(is_array($saved) && 'published' === $saved['result'], 'a person publishes the event translation');
$person_version = $db->versions[0];
review_assert('Tytuł polski' === $person_version['title'] && 7 === $person_version['accepted_by'], 'the event version keeps its title and accepter');

review_person(false);
// The English description changes; its old text is no longer a person's passage, the title still is.
$db->events[70]['description'] = '<h2>Heading</h2><p>Changed English body</p>';
$hash = $class::source_hash_for($db->events[70]);
$body_only = $service->review_write('publish', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 2, 'as' => 'model', 'worker' => 'second-model', 'check' => ['note' => 'body read', 'doubts' => ['description']], 'passages' => [review_passage('<h2>Heading</h2><p>Changed English body</p>', '<h2>Nagłówek</h2><p>Lepsza treść</p>', 'description')]], 7);
review_assert(is_array($body_only) && 'published' === $body_only['result'], 'a model publishes a changed passage over the reviewed live text');
$model_version = $db->versions[1];
review_assert('Tytuł polski' === $model_version['title'], 'the person\'s title stays live after the model\'s publication');
review_assert(['description'] === ($model_version['machine_check']['doubts'] ?? []), 'the model\'s doubts are kept on the new version');
$title_change = $service->review_write('publish', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 3, 'as' => 'model', 'passages' => [review_passage('English title', 'Nowy tytuł', 'title')]], 7);
review_code($title_change, 'review_person_version_present', 'a model cannot replace the person\'s live title without the flag');
$title_replaced = $service->review_write('publish', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 3, 'as' => 'model', 'replace_person_version' => true, 'passages' => [review_passage('English title', 'Nowy tytuł', 'title')]], 7);
review_assert(is_array($title_replaced) && 'Nowy tytuł' === $db->versions[2]['title'], 'the flagged model publication replaces the title');

/* A model's publication leaves a person's working text where it is */
review_person(true);
$service->review_write('save', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 4, 'replace_person_version' => true, 'passages' => [review_passage('English title', 'Osoba tytuł', 'title')]], 7);
$person_draft = json_decode($db->heads['event:70|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['working'];
review_person(false);
$model_publish = $service->review_write('publish', 'event:70', 'pl', ['source_hash' => $hash, 'revision' => 5, 'as' => 'model', 'replace_person_version' => true, 'passages' => [review_passage('<h2>Heading</h2><p>Changed English body</p>', '<h2>Nagłówek</h2><p>Model treść</p>', 'description')]], 7);
review_assert(is_array($model_publish) && 'published' === $model_publish['result'], 'a model publishes while a person has a working text');
$after = json_decode($db->heads['event:70|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert($person_draft['title'] === $after['working']['title'] && 'person' === $after['working']['written_as'], 'a model publication leaves the person\'s working text where it is');

/* A live event text without a stored digest is not confirmed ------------------ */
$review_kind = 'cal_event';
review_person(false);
$db = new Review_Service_DB();
$db->events[71] = review_event(71, 'Digest title', '<p>Digest body</p>');
$service = new IARF_Event_Translation_Service($db);
$hash = 'IARF_Event_Translation_Service'::source_hash_for($db->events[71]);
$model = $service->review_write('publish', 'event:71', 'pl', ['source_hash' => $hash, 'revision' => 0, 'as' => 'model', 'passages' => [review_passage('Digest title', 'Tytuł', 'title'), review_passage('<p>Digest body</p>', '<p>Treść</p>', 'description')]], 7);
review_assert(is_array($model) && 1 === $model['published_revision'], 'a model publishes a fresh event');
$state = json_decode($db->heads['event:71|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
$stored = $state['published']['source_digest'];
unset($state['published']['source_digest']);
$db->heads['event:71|pl']['state_json'] = json_encode($state, JSON_THROW_ON_ERROR);
review_person(true);
$no_digest = $service->review_write('mark_reviewed', 'event:71', 'pl', ['source_hash' => $hash, 'revision' => 1, 'passages' => []], 7);
review_code($no_digest, 'review_state_invalid', 'a live event text without a stored digest is not confirmed');
$state['published']['source_digest'] = $stored;
$db->heads['event:71|pl']['state_json'] = json_encode($state, JSON_THROW_ON_ERROR);
$confirmed = $service->review_write('mark_reviewed', 'event:71', 'pl', ['source_hash' => $hash, 'revision' => 1, 'passages' => []], 7);
review_assert(is_array($confirmed) && 'confirmed' === $confirmed['result'], 'the same text with its digest is confirmed');

/* Activities: a topic title passage beside the body, served only while its English stands */
$review_kind = 'activity';
$db = new Review_Service_DB();
$source = new Review_Activity_Source();
$source->title = 'Faith > Fear';
$service = new IARF_Activity_Translation_Service($db, $source);
$hash = hash('sha256', $source->body);
review_person(true);
$saved = $service->review_write('save', 61, 'pl', ['source_hash' => $hash, 'revision' => 0, 'passages' => [review_passage('Faith > Fear', 'Wiara > strach', 'title'), review_passage('<p>Hello</p>', '<p>Cześć</p>')]], 7);
review_assert(is_array($saved) && 'saved' === $saved['result'], 'a person saves a titled post with a bare greater-than in both titles');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('Wiara > strach' === $state['working']['title'] && '<p>Cześć</p>' === $state['working']['html'], 'the working text carries title and body under the one title key');
review_assert(isset($state['working']['unit_hashes']['title'], $state['working']['unit_hashes']['body']), 'the working text fingerprints both passages');
$published = $service->review_write('publish', 61, 'pl', ['source_hash' => $hash, 'revision' => 1, 'as' => 'person', 'passages' => []], 7);
review_assert(is_array($published) && 'published' === $published['result'], 'a person publishes the titled post');
review_assert('Wiara > strach' === $db->versions[count($db->versions) - 1]['title'], 'the published version row carries the translated title');
review_person(false);
$view = $service->resolve_for_view([61], 'pl', 7);
review_assert(!is_wp_error($view) && 'Wiara > strach' === ($view[61]['title'] ?? null) && '<p>Cześć</p>' === ($view[61]['html'] ?? null), 'the view serves the translated title beside the translated body');
$source->title = 'Faith and fear';
$view = $service->resolve_for_view([61], 'pl', 7);
review_assert(!is_wp_error($view) && '<p>Cześć</p>' === ($view[61]['html'] ?? null) && !isset($view[61]['title']), 'a changed stored title withholds only the title, the body stays live');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
$state['active']['binding_hash'] = IARF_Translation_Contract_V1::fingerprint($source->snapshot(61, 'en', 7)['binding']);
$db->heads['61:pl']['state_json'] = json_encode($state, JSON_THROW_ON_ERROR);
$view = $service->resolve_for_view([61], 'pl', 7);
review_assert(!is_wp_error($view) && '<p>Cześć</p>' === ($view[61]['html'] ?? null) && !isset($view[61]['title']), 'a pre-TR-51 whole-binding hash is still recognised and serves the body');

/* Activities: a body-only publication stays live behind the stored English title */
$db = new Review_Service_DB();
$source = new Review_Activity_Source();
$source->title = 'Faith > Fear';
$service = new IARF_Activity_Translation_Service($db, $source);
review_person(true);
$published = $service->review_write('publish', 61, 'pl', ['source_hash' => $hash, 'revision' => 0, 'as' => 'person', 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć</p>')]], 7);
review_assert(is_array($published) && 'published' === $published['result'], 'a body-only publication of a titled post is accepted');
review_assert('' === ($db->versions[count($db->versions) - 1]['title'] ?? null), 'a body-only version carries no translated title');
$state = json_decode($db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert(!isset($state['active']['unit_hashes']['title']) && IARF_Translation_Record::activity_digest('<p>Hello</p>') === ($state['active']['source_digest'] ?? null), 'a body-only slot stamps neither a title fingerprint nor a titled digest');
review_person(false);
$view = $service->resolve_for_view([61], 'pl', 7);
review_assert(!is_wp_error($view) && '<p>Cześć</p>' === ($view[61]['html'] ?? null) && !isset($view[61]['title']), 'a body-only live translation serves the body and no title');

/* An acceptor's save of a hand-in keeps it in review: its status, writer and hand-in stay, and its texts change */
review_person(true, 7);
$act_db = new Review_Service_DB();
$act_source = new Review_Activity_Source();
$act_service = new IARF_Activity_Translation_Service($act_db, $act_source);
$act_hash = hash('sha256', $act_source->body);
$handed = $act_service->review_write('save', 61, 'pl', ['source_hash' => $act_hash, 'revision' => 0, 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć pierwsza</p>')]], 7);
review_assert(is_array($handed), 'the translator saves the post translation');
$handed = $act_service->review_write('submit', 61, 'pl', ['source_hash' => $act_hash, 'revision' => 1, 'note' => 'please read', 'passages' => []], 7);
review_assert(is_array($handed) && 'handed_in' === $handed['result'], 'the translator hands the post translation in');
review_person(true, 9);
$act_saved = $act_service->review_write('save', 61, 'pl', ['source_hash' => $act_hash, 'revision' => 2, 'may_accept' => true, 'passages' => [review_passage('<p>Hello</p>', '<p>Cześć poprawiona</p>')]], 9);
review_assert(is_array($act_saved) && 'saved' === $act_saved['result'], 'an editor who may accept saves corrections to a hand-in');
$act_working = json_decode($act_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['working'];
review_assert('in_review' === $act_working['status'] && 7 === $act_working['handed_in']['by'] && 'person' === $act_working['written_as'] && 7 === $act_working['written_by'], 'an editor\'s save keeps the hand-in, its writer and the review status');
review_assert('<p>Cześć poprawiona</p>' === $act_working['html'], 'an editor\'s save puts the corrected text into the hand-in');
$act_accepted = $act_service->review_write('accept', 61, 'pl', ['source_hash' => $act_hash, 'revision' => 3, 'may_accept' => true, 'passages' => []], 9);
review_assert(is_array($act_accepted) && 'accepted' === $act_accepted['result'], 'the hand-in is still there to accept after an editor\'s save');

$ev_db = new Review_Service_DB();
$ev_db->events[71] = review_event(71, 'English title', '<p>English body</p>');
$ev_service = new IARF_Event_Translation_Service($ev_db);
$ev_hash = IARF_Event_Translation_Service::source_hash_for($ev_db->events[71]);
review_person(true, 7);
$ev_handed = $ev_service->review_write('save', 'event:71', 'pl', ['source_hash' => $ev_hash, 'revision' => 0, 'passages' => [review_passage('English title', 'Tytuł pierwszy', 'title'), review_passage('<p>English body</p>', '<p>Treść pierwsza</p>', 'description')]], 7);
review_assert(is_array($ev_handed), 'the translator saves the event translation');
$ev_handed = $ev_service->review_write('submit', 'event:71', 'pl', ['source_hash' => $ev_hash, 'revision' => 1, 'note' => 'please read', 'passages' => []], 7);
review_assert(is_array($ev_handed) && 'handed_in' === $ev_handed['result'], 'the translator hands the event translation in');
review_person(true, 9);
$ev_saved = $ev_service->review_write('save', 'event:71', 'pl', ['source_hash' => $ev_hash, 'revision' => 2, 'may_accept' => true, 'passages' => [review_passage('English title', 'Tytuł poprawiony', 'title')]], 9);
review_assert(is_array($ev_saved) && 'saved' === $ev_saved['result'], 'an editor who may accept saves corrections to an event hand-in');
$ev_working = json_decode($ev_db->heads['event:71|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['working'];
review_assert(is_array($ev_working) && 'in_review' === $ev_working['status'] && 7 === $ev_working['handed_in']['by'] && 'person' === $ev_working['written_as'], 'an editor\'s save keeps the event hand-in, its writer and the review status');
$ev_accepted = $ev_service->review_write('accept', 'event:71', 'pl', ['source_hash' => $ev_hash, 'revision' => 3, 'may_accept' => true, 'passages' => []], 9);
review_assert(is_array($ev_accepted) && 'accepted' === $ev_accepted['result'], 'the event hand-in is still there to accept after an editor\'s save');

/* A publication with edits ends the draft it was made from, so a later publication puts no older text back */
review_person(true, 7);
$pub_db = new Review_Service_DB();
$pub_source = new Review_Activity_Source();
$pub_service = new IARF_Activity_Translation_Service($pub_db, $pub_source);
$pub_hash = hash('sha256', $pub_source->body);
review_assert(is_array($pub_service->review_write('save', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 0, 'passages' => [review_passage('<p>Hello</p>', '<p>Wersja A</p>')]], 7)), 'a person saves a draft to publish with edits');
$pub_edited = $pub_service->review_write('publish', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 1, 'as' => 'person', 'passages' => [review_passage('<p>Hello</p>', '<p>Wersja B</p>')]], 7);
review_assert(is_array($pub_edited) && 'published' === $pub_edited['result'], 'a person publishes the draft with an edit');
$pub_again = $pub_service->review_write('publish', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 2, 'as' => 'person', 'passages' => []], 7);
review_code($pub_again, 'review_invalid_request', 'publishing again with nothing typed has nothing to publish');
review_assert('<p>Wersja B</p>' === json_decode($pub_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['active']['html'], 'the second publication leaves the edited text live');
review_assert(null === json_decode($pub_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['working'], 'a publication ends its draft');

/* A hand-in accepted with edits is published by nothing afterwards: the accepted draft is not published again */
review_person(true, 7);
$acc_db = new Review_Service_DB();
$acc_service = new IARF_Activity_Translation_Service($acc_db, $pub_source);
review_assert(is_array($acc_service->review_write('save', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 0, 'passages' => [review_passage('<p>Hello</p>', '<p>Wersja A</p>')]], 7)), 'a translator saves a draft to hand in');
review_assert(is_array($acc_service->review_write('submit', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 1, 'passages' => []], 7)), 'a translator hands the draft in');
$acc_handed = json_decode($acc_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['working'];
review_person(true, 9);
$acc_accepted = $acc_service->review_write('accept', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 2, 'passages' => [review_passage('<p>Hello</p>', '<p>Wersja C</p>')]], 9);
review_assert(is_array($acc_accepted) && 'accepted' === $acc_accepted['result'], 'an editor accepts the hand-in with a correction');
$acc_publish = $acc_service->review_write('publish', 61, 'pl', ['source_hash' => $pub_hash, 'revision' => 4, 'as' => 'model', 'passages' => []], 9);
review_code($acc_publish, 'review_invalid_request', 'after an acceptance nothing is published again, not even by a model');
review_assert('<p>Wersja C</p>' === json_decode($acc_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['active']['html'], 'the accepted correction stays live');

$ev_pub_db = new Review_Service_DB();
$ev_pub_db->events[72] = review_event(72, 'English title', '<p>English body</p>');
$ev_pub_service = new IARF_Event_Translation_Service($ev_pub_db);
$ev_pub_hash = IARF_Event_Translation_Service::source_hash_for($ev_pub_db->events[72]);
review_person(true, 7);
$ev_title = review_passage('English title', 'Tytuł A', 'title');
$ev_body = review_passage('<p>English body</p>', '<p>Treść A</p>', 'description');
review_assert(is_array($ev_pub_service->review_write('save', 'event:72', 'pl', ['source_hash' => $ev_pub_hash, 'revision' => 0, 'passages' => [$ev_title, $ev_body]], 7)), 'a person saves an event draft to publish with edits');
$ev_stale = json_decode($ev_pub_db->heads['event:72|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['working'];
$ev_edited = $ev_pub_service->review_write('publish', 'event:72', 'pl', ['source_hash' => $ev_pub_hash, 'revision' => 1, 'as' => 'person', 'passages' => [review_passage('English title', 'Tytuł B', 'title')]], 7);
review_assert(is_array($ev_edited) && 'published' === $ev_edited['result'], 'a person publishes the event draft with an edit');
$ev_again = $ev_pub_service->review_write('publish', 'event:72', 'pl', ['source_hash' => $ev_pub_hash, 'revision' => 2, 'as' => 'person', 'passages' => []], 7);
review_code($ev_again, 'review_invalid_request', 'publishing an event again with nothing typed has nothing to publish');
review_assert('Tytuł B' === json_decode($ev_pub_db->heads['event:72|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['published']['title'], 'the second event publication leaves the edited title live');

/* A model's publication leaves a person's draft where it is: it is still offered, and the person can publish it */
review_person(true, 7);
$kept_db = new Review_Service_DB();
$kept_source = new Review_Activity_Source();
$kept_service = new IARF_Activity_Translation_Service($kept_db, $kept_source);
$kept_hash = hash('sha256', $kept_source->body);
review_assert(is_array($kept_service->review_write('save', 61, 'pl', ['source_hash' => $kept_hash, 'revision' => 0, 'passages' => [review_passage('<p>Hello</p>', '<p>Moja wersja</p>')]], 7)), 'a person saves a draft beside an empty live text');
review_person(false);
$kept_model = $kept_service->review_write('publish', 61, 'pl', ['source_hash' => $kept_hash, 'revision' => 1, 'as' => 'model', 'worker' => 'model-one', 'check' => ['note' => 'read once', 'doubts' => []], 'passages' => [review_passage('<p>Hello</p>', '<p>Model</p>')]], 7);
review_assert(is_array($kept_model) && 'published' === $kept_model['result'], 'a model publishes its own text');
$kept_state = json_decode($kept_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('<p>Moja wersja</p>' === ($kept_state['working']['html'] ?? null), 'the model\'s publication leaves the person\'s draft in place');
review_assert(1 === IARF_Translation_Record::has_draft('activity', ['state' => $kept_state]), 'the draft is still offered');
review_person(true, 7);
$kept_publish = $kept_service->review_write('publish', 61, 'pl', ['source_hash' => $kept_hash, 'revision' => (int) $kept_model['working_revision'] + (int) $kept_model['active_revision'], 'as' => 'person', 'passages' => []], 7);
review_assert(is_array($kept_publish) && 'published' === $kept_publish['result'], 'the person can publish the draft afterwards');
review_assert('<p>Moja wersja</p>' === json_decode($kept_db->heads['61:pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['active']['html'], 'the person\'s draft is what goes live');

/* The same for an event: a model's publication leaves the person's draft in place, and the person publishes it */
review_person(true, 7);
$kept_events = new Review_Service_DB();
$kept_events->events[73] = review_event(73, 'English title', '<p>English body</p>');
$kept_event_service = new IARF_Event_Translation_Service($kept_events);
$kept_event_hash = IARF_Event_Translation_Service::source_hash_for($kept_events->events[73]);
review_assert(is_array($kept_event_service->review_write('save', 'event:73', 'pl', ['source_hash' => $kept_event_hash, 'revision' => 0, 'passages' => [review_passage('English title', 'Tytuł moja', 'title'), review_passage('<p>English body</p>', '<p>Treść moja</p>', 'description')]], 7)), 'a person saves an event draft beside an empty live text');
// The draft was written before the model's publication below, as in the case of a person who saved in the morning.
$kept_event_saved = json_decode($kept_events->heads['event:73|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
$kept_event_saved['working']['updated_at'] = '2026-12-24 10:00:00';
$kept_events->heads['event:73|pl']['state_json'] = json_encode($kept_event_saved, JSON_THROW_ON_ERROR);
review_person(false);
$kept_event_model = $kept_event_service->review_write('publish', 'event:73', 'pl', ['source_hash' => $kept_event_hash, 'revision' => 1, 'as' => 'model', 'worker' => 'model-one', 'check' => ['note' => 'read once', 'doubts' => []], 'passages' => [review_passage('English title', 'Tytuł modelu', 'title'), review_passage('<p>English body</p>', '<p>Treść modelu</p>', 'description')]], 7);
review_assert(is_array($kept_event_model) && 'published' === $kept_event_model['result'], 'a model publishes its own event title');
$kept_event_state = json_decode($kept_events->heads['event:73|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
review_assert('Tytuł moja' === ($kept_event_state['working']['title'] ?? null), 'the model\'s publication leaves the person\'s event draft in place');
review_assert(1 === IARF_Translation_Record::has_draft('cal_event', ['state' => $kept_event_state]), 'the event draft is still offered');
review_person(true, 7);
$kept_event_publish = $kept_event_service->review_write('publish', 'event:73', 'pl', ['source_hash' => $kept_event_hash, 'revision' => (int) $kept_event_model['working_revision'] + (int) $kept_event_model['published_revision'], 'as' => 'person', 'passages' => []], 7);
review_assert(is_array($kept_event_publish) && 'published' === $kept_event_publish['result'], 'the person can publish the event draft afterwards');
review_assert('Tytuł moja' === json_decode($kept_events->heads['event:73|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['published']['title'], 'the person\'s event draft is what goes live');

echo 'Translation review service test passed (' . $assertions . " assertions).\n";
