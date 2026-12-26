@extends('errors::minimal')

@section('title', __('capell-frontend::errors.maintenance_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '503')
@section('message', __('capell-frontend::errors.maintenance_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.maintenance_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.maintenance_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
