<?php

namespace andmemasin\myabstract\traits;

use andmemasin\myabstract\events\MyActiveRecordEvent;
use andmemasin\myabstract\Module;
use andmemasin\myabstract\MyActiveRecord;
use yii\base\InvalidArgumentException;
use Yii;
use yii\base\InvalidConfigException;
use yii\base\UserException;
use yii\console\Application as ConsoleApplication;
use yii\db\ActiveRecord;
use yii\db\Connection;
use yii\web\Application as WebApplication;
use yii\db\ActiveQuery;
use yii\helpers\Inflector;
use yii\helpers\StringHelper;
use yii\db\Query;

/**
 * General code to be used in MyActiveRecord as well as User class
 * That can not extend MyActiveRecord
 *
 * @property string $timeCreated
 * @property string $timeUpdated
 * @property string $timeClosed
 *
 * @package andmemasin\myabstract
 * @author Tonis Ormisson <tonis@andmemasin.eu>
 */
trait MyActiveTrait
{

    /**
     * @var bool $is_logicDelete by default all deletes are logical deletes
     */
    public bool $is_logicDelete = true;


    // for updater & time & closer id
    public string $userCreatedCol = 'created_by';
    public string $userUpdatedCol = 'updated_by';
    public string $userClosedCol = 'deleted_by';
    public string $timeCreatedCol = 'created_at';
    public string $timeUpdatedCol = 'updated_at';
    public string $timeClosedCol = 'deleted_at';





    /**
     * {@inheritdoc}
     * @param ?array<int, string> $attributeNames
     */
    public function save($runValidation = true, $attributeNames = null) : bool
    {
        $userId = $this->userId();
        if ($this->isNewRecord) {
            $this->{$this->timeClosedCol} = null;
            $this->{$this->userCreatedCol} = $userId;
            $this->{$this->timeCreatedCol} = $this->currentDatetime();
        }
        $this->{$this->userUpdatedCol} = $userId;
        $this->{$this->timeUpdatedCol} = $this->currentDatetime();
        return parent::save($runValidation, $attributeNames);

    }



    private function currentDatetime(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }



    /**
     * Get an User id for the record manipulation
     */
    private function userId() : int
    {
        $id = 1;
        /** @var \yii\base\Application $app */
        $app = Yii::$app;
        if ($app instanceof ConsoleApplication) {
            return $id;
        }
        if (!isset(Yii::$app->user) || empty(Yii::$app->user->identity)) {
            return $id;
        }
        // an identity outside the user class line (an API token) has no row in the user table; a parent class, as
        // Da\User\Model\User is of the host's User, is still the user
        $module = $app->getModule('myabstract');
        $identity = Yii::$app->user->identity;
        if ($module instanceof Module && $module->userClassName !== ''
            && !$identity instanceof $module->userClassName && !is_a($module->userClassName, $identity::class, true)) {
            return $id;
        }
        if ($app instanceof WebApplication) {
            $id = $app->user->getId();
            if (empty($id)) {
                $id = 1;
            }
        }
        $id = intval($id);
        if ($id ===0) {
            $id = 1;
        }

        return $id;

    }



    /**
     * Return a label for the model eg for display lists, selections
     * this method must be overridden
     */
    public function label() : string
    {
        return "";
    }

    /**
     * Get Model name for views.
     * This method needs to be overridden
     * @return string Model display name
     */
    public static function modelName() : string
    {
        return Inflector::camel2words(StringHelper::basename(self::tableName()));
    }

    /**
     * Override delete function to make it logical delete
     * {@inheritdoc}
     */
    public function delete()
    {
        if ($this->is_logicDelete) {
            return $this->logicalDelete();
        }
        return parent::delete();
    }

    private function logicalDelete() : int
    {
        $this->beforeDelete();
        // don't put new data if deleting
        $this->setAttributes($this->oldAttributes);

        // delete logically
        if ($this->userUpdatedCol) {
            $this->{$this->userUpdatedCol} = $this->userId();
        }
        if ($this->userClosedCol) {
            $this->{$this->userClosedCol} = $this->userId();
        }

        if ($this->timeUpdatedCol) {
            $this->{$this->timeUpdatedCol} = $this->currentDatetime();
        }

        if ($this->timeClosedCol) {
            $this->{$this->timeClosedCol} = $this->currentDatetime();
        }

        // don't validate on deleting
        if ($this->save(false)) {
            $this->afterDelete();
            /** @var MyActiveRecordEvent $event */
            $event = Yii::createObject(MyActiveRecordEvent::class, [$this]);
            $this->trigger(MyActiveRecordEvent::EVENT_AFTER_SOFT_DELETE, $event);
            return 1;
        }

        throw new UserException('Error deleting model');
    }


    /**
     * @param ActiveRecord[] $objects
     * @param array<string, string> $replaceParams
     * @return void
     * @throws \yii\base\InvalidConfigException
     * @throws \yii\db\Exception
     */
    public static function bulkCopy(array $objects, array $replaceParams)  : void
    {
        /**
         * @var ActiveRecord $model
         */
        $model = Yii::createObject(static::class);
        if (empty($objects)) {
            return;
        }

        $rows = [];
        $cols = [];
        foreach ($objects as $object) {
            if (empty($object->attributes)) {
                throw new InvalidArgumentException('Missing object attributes in ' . get_called_class() . ' ' . __FUNCTION__);
            }
            $row = $object->attributes;
            $cols = $model->attributes();
            foreach ($replaceParams as $key =>$value) {
                // remove primary keys (assuming auto-increment)
                foreach ($model->primaryKey() as $pk) {
                    unset($row[$pk]);
                }
                // remove pk fields from cols
                $cols = array_diff($cols, $model->primaryKey());
                $row[$key] = $value;
            }
            $rows[] = $row;

        }
        self::dbConnection()->createCommand()->batchInsert(parent::tableName(), $cols, $rows)->execute();

    }

    /**
     * Bulk delete (logic) objects based on the conditions set  in $params
     * NB! this does NOT call before/after delete
     * @param array<mixed, mixed> $params Array with the WHERE conditions as per QueryBuilder eg ['id'=>1] or.. ['>','id',3]
     * @throws \yii\base\InvalidConfigException
     * @throws \yii\db\Exception
     */
    public static function bulkDelete(array $params) : void
    {
        /**
         * @var MyActiveRecord
         */
        $model = Yii::createObject(static::class);

        if (empty($params)) {
            throw new InvalidArgumentException('No conditions defined for ' . get_called_class() . ' ' . __FUNCTION__);
        }


        $baseParams = [
            $model->timeClosedCol => $model->currentDatetime(),
            $model->userClosedCol => $model->userId(),
            $model->timeUpdatedCol=>$model->currentDatetime(),
            $model->userUpdatedCol =>$model->userId(),
        ];

        $conditions = [];
        $conditions[] = 'and';
        $conditions[] = ['is', static::tableName() . '.`' . $model->timeClosedCol . '`', null];
        $conditions[] = $params;
        self::dbConnection()->createCommand()->update(parent::tableName(), $baseParams, $conditions)->execute();
    }


    private static function dbConnection(): Connection
    {
        $app = Yii::$app;
        if ($app === null) {
            throw new InvalidConfigException('Yii application is not configured');
        }

        $db = $app->get('db');
        if (!$db instanceof Connection) {
            throw new InvalidConfigException('Yii db component must be an instance of ' . Connection::class);
        }

        return $db;
    }


    /**
     * {@inheritdoc}
     * @return array<int, mixed>
     */
    public function rules()
    {
        return [
            [[$this->userCreatedCol, $this->userUpdatedCol, $this->userClosedCol], 'integer'],
            [[$this->timeCreatedCol, $this->timeUpdatedCol, $this->timeClosedCol], 'safe'],
        ];
    }

    /**
     * {@inheritdoc}
     * @return array<string, string>
     */
    public function attributeLabels()
    {
        return [
            $this->userCreatedCol => Yii::t('app', 'Created by'),
            $this->userUpdatedCol => Yii::t('app', 'Updated by'),
            $this->userClosedCol => Yii::t('app', 'Closed by'),
            $this->timeCreatedCol => Yii::t('app', 'Created at'),
            $this->timeUpdatedCol => Yii::t('app', 'Updated at'),
            $this->timeClosedCol => Yii::t('app', 'Closed at'),
        ];
    }

    /**
     * Only returns models that have not been closed
     * @return ActiveQuery<static>
     */
    public static function find() : ActiveQuery
    {
        /** @var MyActiveRecord $model */
        $model = Yii::createObject(static::class);
        return parent::find()
            ->andWhere($model->timeClosedCondition());
    }

    /**
     * @return ActiveQuery<static>
     */
    public static function findWithDeleted() : ActiveQuery
    {
        return parent::find();
    }

    /**
     * @return array<mixed>
     */
    public function timeClosedCondition(?string $tableName = null) : array
    {
        /** @var MyActiveRecord $child */
        $child = Yii::createObject(static::class);
        if($tableName === null) {
            $tableName =  static::tableName();
        }

        return ['is', $tableName . '.' . $child->timeClosedCol, null];
    }



    /**
     * @param array<int, mixed> $filter
     * @return int
     * @deprecated @since 5.0.0
     */
    public static function getCount(array $filter = []) : int
    {
        $query = self::find();
        if (count($filter) === 0) {
            return intval($query->count());
        }

        return intval($query->andFilterWhere($filter)->count());
    }


    /**
     * Copy a model to a new model while replacing some params with new values
     * @param array<string, mixed> $map map of old model attribute as keys and new values as values
     * @throws yii\base\UserException
     */
    public static function copy(ActiveRecord $model, array $map): ?static
    {
        /** @var static $newModel */
        $newModel = Yii::createObject(static::class);
        $newModel->attributes = $model->attributes;
        foreach ($map as $key => $value) {
            $newModel->{$key} = $value;
        }
        if ($newModel->save()) {
            return $newModel;
        }
        throw new UserException('Error copying model');
    }


    public function getTimeCreated() : string
    {
        return $this->{$this->timeCreatedCol};
    }

    public function getTimeUpdated() : string
    {
        return $this->{$this->timeUpdatedCol};
    }

    public function getTimeClosed() : ?string
    {
        return $this->{$this->timeClosedCol};
    }

    /**
     * @param array<string, mixed> $row
     * @return static
     * @throws \yii\base\InvalidConfigException
     */
    public static function instantiate($row)
    {
        // overriding the (new) with CreateObject() to get to use the di container for find() methods
        /** @var static $model */
        $model = Yii::createObject(static::class);
        return $model;
    }


}
