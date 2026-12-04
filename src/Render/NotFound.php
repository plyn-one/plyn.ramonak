<?php
declare(strict_types=1);

namespace Ramonak\Render;

/**
 * What not_found() in a template throws: its address asks for something the page does not have (a page of a list past
 * the last), so the visitor gets the site's not-found page with 404, not a page that only looks found.
 */
final class NotFound extends \RuntimeException
{
}
