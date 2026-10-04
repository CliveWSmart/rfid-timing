<?php
// Top menu shared by all pages. Add a page here when it exists.
function nav(string $active): void {
    $pages = ['index.php' => 'Live', 'events.php' => 'Events'];
    echo '<nav>';
    foreach ($pages as $file => $label) {
        echo '<a href="', $file, '"', $file === $active ? ' class="active" aria-current="page"' : '', '>', $label, '</a>';
    }
    echo '</nav>';
}
