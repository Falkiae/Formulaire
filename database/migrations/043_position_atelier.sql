-- Migration 043 — Position exacte de l'atelier de Visé.
--
-- L'atelier était placé au centre de Visé, à 1,4 km de la rue des Cyclistes
-- Frontières 24. Cette position sert à l'itinéraire envoyé aux clients, à la
-- route du planning et aux kilomètres de la page Trajets.
-- Source : BeST Address (BOSA, données ouvertes), numéro 24.
--
-- À importer une fois, dans phpMyAdmin, dans la base de la PLATEFORME (celle
-- qui contient les tables bookings et customers). Rejouable sans risque.

SET NAMES utf8mb4;

UPDATE locations
   SET lat = 50.7467900, lng = 5.7065800
 WHERE postal_code = '4600' AND address_line LIKE '%Cyclistes%24%';
