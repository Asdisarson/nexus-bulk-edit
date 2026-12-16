<?php
namespace NexusBulkEdit\Save;

defined( 'ABSPATH' ) || exit;

/** A save this plugin turned down on purpose. Its message is written for the person editing and is safe to show. */
final class Refusal extends \RuntimeException {
}
