<?php

namespace YaleREDCap\SecurityAccessGroups;

/**
 * Helpers for rewriting the details (data_values) of REDCap log entries.
 *
 * Starting in REDCap 17.5.10, REDCap adds an audit snapshot of the saved rights to user and role log entries.
 * The snapshot is always the final line of data_values: "rights = <JSON>", separated from the rest by ",\n".
 * When this module replaces the details of one of those entries, it must keep that snapshot.
 */
class LogDataValues
{
    private const SNAPSHOT_PREFIX = 'rights = ';

    /**
     * Get REDCap's rights snapshot line from a log entry's details
     * @param string|null $dataValues
     * @return string The snapshot line, or '' if the entry has none
     */
    public static function getRightsSnapshot(?string $dataValues) : string
    {
        if ( $dataValues === null || $dataValues === '' ) {
            return '';
        }
        // The snapshot JSON never contains a line break, so it is always the whole last line
        $lastLineStart = strrpos($dataValues, "\n");
        $lastLine      = $lastLineStart === false ? $dataValues : substr($dataValues, $lastLineStart + 1);
        return str_starts_with($lastLine, self::SNAPSHOT_PREFIX) ? $lastLine : '';
    }

    /**
     * Build new details for a log entry, keeping REDCap's rights snapshot from the original details
     * @param string $newDataValues The details this module wants to show
     * @param string|null $originalDataValues The entry's current details
     * @return string
     */
    public static function keepRightsSnapshot(string $newDataValues, ?string $originalDataValues) : string
    {
        $snapshot = self::getRightsSnapshot($originalDataValues);
        if ( $snapshot === '' ) {
            return $newDataValues;
        }
        $newDataValues = rtrim($newDataValues);
        return ($newDataValues === '' ? '' : $newDataValues . ",\n") . $snapshot;
    }

    /**
     * Escape text for use in a MySQL LIKE pattern
     * @param string $text
     * @return string
     */
    public static function escapeLike(string $text) : string
    {
        return addcslashes($text, '\\%_');
    }
}
