<?php

namespace App\Services;

/**
 * Classement des actions du journal (ActivityLog::action) : catégorie, badge et caractère opérationnel.
 * Une action est « opérationnelle » quand elle est diffusée au flux du tableau de bord
 * (LogService::BROADCAST_ACTIONS) ; toutes les autres ne figurent que dans l'audit.
 */
class ActivityCatalog
{
public const CATEGORIES = ['Paiements', 'Commandes', 'Tables', 'Menu', 'Stock', 'Paramètres', 'Connexions', 'Utilisateurs'];
    /** Partie de l'action avant le point -> catégorie. Une action inconnue tombe dans « Paramètres ». */
    private const BY_PREFIX = [
        'auth' => 'Connexions',
        'order' => 'Commandes',
        'payment' => 'Paiements',
        'collection_request' => 'Paiements',
        'invoice' => 'Paiements',
        'z_report' => 'Paiements',
        'cash_session' => 'Paiements',
        'table' => 'Tables',
        'tables' => 'Tables',
        'menu' => 'Menu',
        'category' => 'Menu',
        'supplement' => 'Menu',
        'stock' => 'Stock',
        'user' => 'Utilisateurs',
        'cash_register' => 'Paramètres',
        'payment_number' => 'Paramètres',
        'restaurant' => 'Paramètres',
    ];

    private const DEFAULT_BADGE = [
        'Paiements' => 'Paiement',
        'Commandes' => 'Commande',
        'Tables' => 'Table',
        'Menu' => 'Menu',
        'Paramètres' => 'Configuration',
        'Connexions' => 'Connexion',
        'Utilisateurs' => 'Utilisateur',
        'Stock' => 'Stock',
    ];

    private const BADGES = [
        'order.sent_to_kitchen' => 'Cuisine',
        'order.status_updated' => 'Cuisine',
        'order.cancelled' => 'Annulation',
        'collection_request.created' => 'Encaissement',
        'collection_request.validated' => 'Encaissement',
        'collection_request.cancelled' => 'Encaissement',
        'invoice.issued' => 'Facture',
        'z_report.closed' => 'Clôture Z',
        'cash_session.opened' => 'Fond de caisse',
        'cash_session.movement' => 'Mouvement de caisse',
        'cash_session.closed' => 'Clôture caisse',
        'cash_register.created' => 'Caisse',
        'cash_register.updated' => 'Caisse',
        'cash_register.deleted' => 'Caisse',
        'payment_number.created' => 'Mobile Money',
        'payment_number.updated' => 'Mobile Money',
        'payment_number.deleted' => 'Mobile Money',
        'restaurant.fiscal_settings_updated' => 'Fiscalité',
        'menu.item_out_of_stock' => 'Alerte',
        'menu.item_in_stock' => 'Menu',
        'supplement.created' => 'Supplément',
        'supplement.deleted' => 'Supplément',
                'stock.restocked' => 'Ravitaillement',
        'stock.adjusted' => 'Ajustement',
        'stock.recipe_updated' => 'Recette',
    ];

    public static function categoryOf(string $action): string
    {
        return self::BY_PREFIX[explode('.', $action)[0]] ?? 'Paramètres';
    }

    public static function badgeOf(string $action): string
    {
        return self::BADGES[$action] ?? self::DEFAULT_BADGE[self::categoryOf($action)];
    }

    public static function isOperational(string $action): bool
    {
        return in_array($action, LogService::BROADCAST_ACTIONS, true);
    }
}
