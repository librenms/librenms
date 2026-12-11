<?php

declare(strict_types=1);

/*
* This program is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with this program.  If not, see <https://www.gnu.org/licenses/>.
*
* @package    LibreNMS
* @link       https://www.librenms.org
* @copyright  2020 LibreNMS
* @author     Cercel Valentin <crc@nuamchefazi.ro>
*/

namespace LibreNMS\Applications;

class MailcowPostfix extends ApplicationDefinition
{
    public const string TYPE = 'mailcow-postfix';
    protected const ?string DOCS = 'Mailcow-dockerized postfix';
    protected const ?string NAME = 'mailcow-dockerized postfix';

    protected const array GRAPHS = [
        'emails' => 'E-mail(s)',
        'traffic' => 'Traffic',
        'domains' => 'Domain(s)',
    ];
}
